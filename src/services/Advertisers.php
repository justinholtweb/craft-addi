<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use DateTime;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Advertiser;

use function CraftCms\Cms\action_url;

/**
 * Advertisers (Pro): who bought an ad, and the link to their report.
 */
class Advertisers
{
    public function __construct(private readonly Tokens $tokens) {}

    /** @return Advertiser[] */
    public function getAllAdvertisers(): array
    {
        return DB::table(Tables::ADVERTISERS)
            ->orderBy('name')
            ->get()
            ->map(fn ($row) => Advertiser::fromRow($row))
            ->all();
    }

    public function getAdvertiserByEmail(string $email): ?Advertiser
    {
        $row = DB::table(Tables::ADVERTISERS)->where('email', $email)->orderBy('id')->first();

        return $row ? Advertiser::fromRow($row) : null;
    }

    public function getAdvertiserById(int $id): ?Advertiser
    {
        $row = DB::table(Tables::ADVERTISERS)->where('id', $id)->first();

        return $row ? Advertiser::fromRow($row) : null;
    }

    public function saveAdvertiser(Advertiser $advertiser, bool $runValidation = true): bool
    {
        if ($runValidation && ! $advertiser->validate()) {
            return false;
        }

        $now = Query::prepareDateForDb(new DateTime);
        $columns = [
            'name' => $advertiser->name,
            'email' => $advertiser->email ?: null,
            'notes' => $advertiser->notes ?: null,
            'reportFrequency' => $advertiser->reportFrequency,
            'dateUpdated' => $now,
        ];

        if ($advertiser->id) {
            DB::table(Tables::ADVERTISERS)->where('id', $advertiser->id)->update($columns);
        } else {
            $advertiser->reportKey = $this->newKey();
            $advertiser->uid = (string) Str::uuid();
            $advertiser->id = (int) DB::table(Tables::ADVERTISERS)->insertGetId($columns + [
                'reportKey' => $advertiser->reportKey,
                'dateCreated' => $now,
                'uid' => $advertiser->uid,
            ]);
        }

        return true;
    }

    public function deleteAdvertiserById(int $id): bool
    {
        // Ads keep running; their advertiserId is set null by the foreign key.
        return DB::table(Tables::ADVERTISERS)->where('id', $id)->delete() > 0;
    }

    /** Revokes every report link handed out so far. */
    public function rotateKey(Advertiser $advertiser): void
    {
        $advertiser->reportKey = $this->newKey();
        DB::table(Tables::ADVERTISERS)->where('id', $advertiser->id)->update(['reportKey' => $advertiser->reportKey]);
    }

    /**
     * A link the advertiser can open without an account.
     *
     * Signed over the id *and* the current key, so rotating the key kills it. Uses the `report`
     * token kind, which no other endpoint accepts. The same `actions/addi/report/view` path as
     * Addi 5, so links already handed out keep working.
     */
    public function reportUrl(Advertiser $advertiser): string
    {
        return action_url('addi/report/view', [
            Tokens::PARAM => $this->tokens->report((int) $advertiser->id, $advertiser->reportKey),
        ]);
    }

    /** The advertiser a report token names, if the token is valid and the key still current. */
    public function advertiserForReportToken(string $token): ?Advertiser
    {
        $claim = $this->tokens->verifyReport($token);

        if ($claim === null) {
            return null;
        }

        $advertiser = $this->getAdvertiserById($claim['advertiserId']);

        if ($advertiser === null || $advertiser->reportKey === '' || ! hash_equals($advertiser->reportKey, $claim['reportKey'])) {
            return null;
        }

        return $advertiser;
    }

    /** @return int[] */
    public function adIds(Advertiser $advertiser): array
    {
        return array_map('intval', Ad::find()->advertiserId($advertiser->id)->status(null)->ids());
    }

    private function newKey(): string
    {
        return strtolower(Str::random(32));
    }
}
