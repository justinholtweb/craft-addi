<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\helpers\FileHelper;
use DateTime;
use justinholtweb\addi\Plugin;
use MaxMind\Db\Reader;
use PharData;
use RuntimeException;
use Throwable;

/**
 * Country and region from a MaxMind database (Pro).
 *
 * The CDN header stays the first answer, because it costs nothing. The database is for sites
 * without one, and for regions, which no common CDN header carries.
 *
 * The address is looked up in memory and forgotten. Nothing about it is written anywhere: no
 * log line, no cache entry keyed on it. Private and reserved addresses are never looked up.
 */
class Geo extends Component
{
    /** The default file name `addi/geo/update` writes, under `@storage/addi`. */
    public const DEFAULT_EDITION = 'GeoLite2-City';

    public const EDITIONS = ['GeoLite2-City', 'GeoLite2-Country', 'GeoIP2-City', 'GeoIP2-Country'];

    private const DOWNLOAD_URL = 'https://download.maxmind.com/geoip/databases/%s/download?suffix=tar.gz';

    private ?Reader $reader = null;
    private bool $opened = false;

    /** @var array<string, array{country: ?string, region: ?string}|null> */
    private array $memo = [];

    /**
     * @return array{country: ?string, region: ?string}|null
     */
    public function lookup(string $ip): ?array
    {
        if (array_key_exists($ip, $this->memo)) {
            return $this->memo[$ip];
        }

        $result = null;

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ($reader = $this->reader()) !== null) {
            try {
                $record = $reader->get($ip);
                $result = is_array($record) ? self::parseRecord($record) : null;
            } catch (Throwable $e) {
                Craft::warning('Addi geo lookup failed: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
            }
        }

        // A page can ask several times (each ad with a country rule); one visitor, one lookup.
        if (count($this->memo) > 256) {
            $this->memo = [];
        }

        return $this->memo[$ip] = $result;
    }

    /**
     * The fields Addi reads from a City or Country record.
     *
     * @param array<string, mixed> $record
     * @return array{country: ?string, region: ?string}
     */
    public static function parseRecord(array $record): array
    {
        $country = $record['country']['iso_code'] ?? $record['registered_country']['iso_code'] ?? null;
        $country = is_string($country) && preg_match('/^[A-Z]{2}$/', $country) ? $country : null;
        $sub = $record['subdivisions'][0]['iso_code'] ?? null;

        return [
            'country' => $country,
            'region' => $country !== null && is_string($sub) && preg_match('/^[A-Z0-9]{1,3}$/', $sub) ? $country . '-' . $sub : null,
        ];
    }

    /** The database file in use, or null when there is none. */
    public function databasePath(): ?string
    {
        $configured = trim(\justinholtweb\addi\models\Settings::env(Plugin::getInstance()->getSettings()->geoDatabasePath));
        $path = $configured !== '' ? Craft::getAlias($configured) : $this->defaultPath();

        // getAlias() answers false for an unknown alias, whatever its docblock says.
        $path = (string)$path;

        return $path !== '' && is_file($path) ? $path : null;
    }

    public function defaultPath(string $edition = self::DEFAULT_EDITION): string
    {
        return Craft::getAlias('@storage') . '/addi/' . $edition . '.mmdb';
    }

    /**
     * For the settings page: what is loaded, and how old it is.
     *
     * @return array{ok: bool, path: ?string, type: ?string, built: ?DateTime, error: ?string}
     */
    public function status(): array
    {
        $path = $this->databasePath();

        if ($path === null) {
            return ['ok' => false, 'path' => null, 'type' => null, 'built' => null, 'error' => Craft::t('addi', 'No database file found.')];
        }

        try {
            $reader = new Reader($path);
            $meta = $reader->metadata();
            $reader->close();

            return [
                'ok' => true,
                'path' => $path,
                'type' => $meta->databaseType,
                'built' => (new DateTime())->setTimestamp($meta->buildEpoch),
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'path' => $path, 'type' => null, 'built' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Downloads a MaxMind database with the account's licence key and swaps it in atomically.
     *
     * @return string The path written.
     */
    public function update(string $accountId, string $licenseKey, string $edition = self::DEFAULT_EDITION, ?string $target = null): string
    {
        if (!in_array($edition, self::EDITIONS, true)) {
            throw new RuntimeException("Unknown edition “{$edition}”.");
        }

        if ($accountId === '' || $licenseKey === '') {
            throw new RuntimeException('A MaxMind account ID and licence key are both needed.');
        }

        $target ??= $this->defaultPath($edition);
        $work = Craft::$app->getPath()->getTempPath() . '/addi-geo-' . bin2hex(random_bytes(6));
        FileHelper::createDirectory($work);

        try {
            $archive = $work . '/db.tar.gz';
            Craft::createGuzzleClient()->get(sprintf(self::DOWNLOAD_URL, $edition), [
                'auth' => [$accountId, $licenseKey],
                'sink' => $archive,
                'timeout' => 120,
            ]);

            $gz = new PharData($archive);
            $gz->decompress();
            (new PharData($work . '/db.tar'))->extractTo($work, null, true);

            $found = null;

            foreach (FileHelper::findFiles($work, ['only' => ['*.mmdb']]) as $file) {
                $found = $file;
                break;
            }

            if ($found === null) {
                throw new RuntimeException('The download had no .mmdb file in it.');
            }

            // Refuse anything that will not open, rather than replace a good file with a bad one.
            (new Reader($found))->close();

            FileHelper::createDirectory(dirname($target));
            $staging = $target . '.new';
            copy($found, $staging);
            rename($staging, $target);
        } finally {
            FileHelper::removeDirectory($work);
        }

        $this->close();

        return $target;
    }

    public function close(): void
    {
        $this->reader?->close();
        $this->reader = null;
        $this->opened = false;
        $this->memo = [];
    }

    private function reader(): ?Reader
    {
        if (!$this->opened) {
            $this->opened = true;
            $path = $this->databasePath();

            if ($path !== null) {
                try {
                    $this->reader = new Reader($path);
                } catch (Throwable $e) {
                    Craft::warning('Addi could not open the geo database: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
                }
            }
        }

        return $this->reader;
    }
}
