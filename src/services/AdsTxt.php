<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use craft\base\Component;
use justinholtweb\addi\Plugin;

/**
 * `/ads.txt`.
 *
 * Served by a site route rather than written to the web root: a file in the web root is a
 * deployment artefact somebody has to remember, and this keeps the content in project config with
 * the rest of the settings. If the web server already has a real `ads.txt` it will answer first,
 * and the settings screen says so.
 */
class AdsTxt extends Component
{
    /** Google's certification authority ID, the fourth field of every AdSense line. */
    public const GOOGLE_TAG_ID = 'f08c47fec0942fa0';

    public function content(): string
    {
        $settings = Plugin::getInstance()->getSettings();
        $lines = preg_split('/\r\n|\r|\n/', trim($settings->adsTxt)) ?: [];
        $lines = array_map('rtrim', $lines);

        $publisher = $settings->getAdsensePublisherId();

        if ($settings->adsTxtAutoAdsense && $publisher !== '') {
            $pub = preg_replace('/^ca-/', '', $publisher);
            $present = false;

            foreach ($lines as $line) {
                if (preg_match('/^\s*google\.com\s*,\s*' . preg_quote((string)$pub, '/') . '\s*,/i', $line)) {
                    $present = true;
                    break;
                }
            }

            if (!$present) {
                $lines[] = 'google.com, ' . $pub . ', DIRECT, ' . self::GOOGLE_TAG_ID;
            }
        }

        $lines = array_values(array_filter($lines, static fn(string $line) => $line !== ''));

        return $lines ? implode("\n", $lines) . "\n" : '';
    }

    /**
     * Lines that are neither comments, variables nor `domain, id, DIRECT|RESELLER[, tagid]`.
     *
     * @return array<int, string> line number (1-based) => line
     */
    public function problems(string $text): array
    {
        $problems = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $i => $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $line = trim(explode('#', $line, 2)[0]);

            if (preg_match('/^(contact|subdomain|ownerdomain|managerdomain|inventorypartnerdomain)\s*=/i', $line)) {
                continue;
            }

            if (!preg_match('/^[a-z0-9.\-]+\.[a-z]{2,}\s*,\s*[^,\s]+\s*,\s*(DIRECT|RESELLER)\s*(,\s*[^,\s]+\s*)?$/i', $line)) {
                $problems[$i + 1] = $line;
            }
        }

        return $problems;
    }

    /** Whether a physical file would shadow the route. */
    public function staticFileExists(): bool
    {
        $webroot = \Craft::getAlias('@webroot', false);

        return is_string($webroot) && is_file($webroot . DIRECTORY_SEPARATOR . 'ads.txt');
    }
}
