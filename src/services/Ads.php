<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use DateTime;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Plugin;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

use function CraftCms\Cms\currentUser;

/**
 * Ads: the handle authority, group membership, purification and the code permission.
 */
class Ads
{
    /**
     * What `{url}` becomes while the sanitiser looks at it. A sanitiser would otherwise drop a
     * brace-delimited href; `.invalid` is reserved, so it can never be a real link.
     */
    public const string URL_SENTINEL = 'https://addi.invalid/click';

    /** The elements rich content may use — Addi 5's HTML Purifier allowlist, unchanged. */
    public const array ALLOWED = [
        'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
        'span' => ['class'], 'div' => ['class'],
        'a' => ['href', 'title', 'target', 'rel', 'class'],
        'img' => ['src', 'alt', 'width', 'height', 'class'],
        'ul' => [], 'ol' => [], 'li' => [], 'small' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'blockquote' => [],
    ];

    /** Removed with everything inside them, not just unwrapped. */
    public const array DROPPED = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select',
        'textarea', 'option', 'noscript', 'template', 'svg', 'math', 'link', 'meta', 'base', 'frame',
        'frameset', 'title', 'head',
    ];

    public const array ALLOWED_REL = ['noopener', 'noreferrer', 'nofollow', 'sponsored'];

    /** @var array<string, Ad[]> */
    private array $groupMemo = [];

    private ?HtmlSanitizer $sanitizer = null;

    public function getAdById(int $id): ?Ad
    {
        return Ad::find()->id($id)->status(null)->one();
    }

    public function getAdByHandle(string $handle): ?Ad
    {
        return Ad::find()->handle($handle)->status(null)->one();
    }

    public function getAdByUid(string $uid): ?Ad
    {
        return Ad::find()->uid($uid)->status(null)->one();
    }

    /**
     * Asked of the table, trashed rows included: a trashed ad's handle is parked
     * (`handle--trashed-<id>`) rather than held, so it never collides.
     */
    public function handleIsTaken(string $handle, ?int $exceptId = null): bool
    {
        return DB::table(Tables::ADS)
            ->where('handle', $handle)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    public function uniqueHandle(string $handle, ?int $exceptId = null): string
    {
        $i = 2;
        $candidate = $handle;

        while ($this->handleIsTaken($candidate, $exceptId)) {
            $candidate = $handle.'-'.$i++;
        }

        return $candidate;
    }

    /**
     * Whether whoever is saving may add or change script.
     *
     * A signed-in user is held to their permission wherever the save comes from — including a
     * console command that signed somebody in. With nobody signed in, a console run is a deploy,
     * not a person, and is trusted; a web request is refused (no anonymous path should ever reach
     * an ad save, and if one does it must not be able to write script).
     */
    public function currentUserMayWriteCode(): bool
    {
        $user = currentUser();

        if ($user !== null) {
            return $user->can(Plugin::PERMISSION_CODE_ADS);
        }

        return app()->runningInConsole();
    }

    /**
     * Cleans rich content.
     *
     * No script, no event handlers, no iframes, no forms — what is left is the formatting a
     * creative needs. `{url}` survives as the tracked click link.
     */
    public function purify(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $html = str_replace(Ad::URL_PLACEHOLDER, self::URL_SENTINEL, $html);
        $clean = $this->sanitizer()->sanitize($html);

        // Values the allowlist can't express: frames are `_blank` or nothing, and `rel` keeps
        // only the tokens a link to an advertiser needs.
        $clean = (string) preg_replace_callback('/\starget="([^"]*)"/i', static fn (array $m) => strtolower($m[1]) === '_blank' ? ' target="_blank"' : '', $clean);
        $clean = (string) preg_replace_callback('/\srel="([^"]*)"/i', static function (array $m): string {
            $tokens = array_values(array_intersect(preg_split('/\s+/', strtolower(trim($m[1]))) ?: [], self::ALLOWED_REL));

            return $tokens === [] ? '' : ' rel="'.implode(' ', $tokens).'"';
        }, $clean);

        return str_replace(self::URL_SENTINEL, Ad::URL_PLACEHOLDER, $clean);
    }

    private function sanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer === null) {
            $config = new HtmlSanitizerConfig()
                ->defaultAction(HtmlSanitizerAction::Block)
                ->allowLinkSchemes(['http', 'https', 'mailto'])
                ->allowRelativeLinks()
                ->allowMediaSchemes(['http', 'https'])
                ->allowRelativeMedias()
                ->withMaxInputLength(-1);

            foreach (self::ALLOWED as $element => $attributes) {
                $config = $config->allowElement($element, $attributes);
            }

            foreach (self::DROPPED as $element) {
                $config = $config->dropElement($element);
            }

            $this->sanitizer = new HtmlSanitizer($config);
        }

        return $this->sanitizer;
    }

    // Group membership

    /** @return array<string, int> groupUid => weight */
    public function getGroupWeightsForAd(int $adId): array
    {
        return DB::table(Tables::GROUP_ADS)
            ->where('adId', $adId)
            ->pluck('weight', 'groupUid')
            ->map(fn ($w) => (int) $w)
            ->all();
    }

    /**
     * Sets which groups an ad is in, and its weight in each. A group the ad is newly added to puts
     * it at the end of that group's order.
     *
     * @param  array<string, int>  $weights  groupUid => weight
     */
    public function saveGroupWeights(int $adId, array $weights): void
    {
        $existing = $this->getGroupWeightsForAd($adId);
        $removed = array_diff(array_keys($existing), array_keys($weights));
        $now = Query::prepareDateForDb(new DateTime);

        if ($removed) {
            DB::table(Tables::GROUP_ADS)->where('adId', $adId)->whereIn('groupUid', array_values($removed))->delete();
        }

        foreach ($weights as $groupUid => $weight) {
            if (array_key_exists($groupUid, $existing)) {
                if ($existing[$groupUid] !== $weight) {
                    DB::table(Tables::GROUP_ADS)->where('adId', $adId)->where('groupUid', $groupUid)
                        ->update(['weight' => $weight, 'dateUpdated' => $now]);
                }

                continue;
            }

            $next = (int) DB::table(Tables::GROUP_ADS)->where('groupUid', $groupUid)->max('sortOrder') + 1;

            DB::table(Tables::GROUP_ADS)->insert([
                'groupUid' => $groupUid,
                'adId' => $adId,
                'weight' => $weight,
                'sortOrder' => $next,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => (string) Str::uuid(),
            ]);
        }

        $this->groupMemo = [];
    }

    /**
     * Replaces a group's members, in order — the group screen's save.
     *
     * @param  array<array-key, mixed>  $adIds  In display order.
     * @param  array<array-key, mixed>  $weights  adId => weight; members without one keep theirs, or take
     *                                            the ad's default.
     */
    public function setGroupMembers(string $groupUid, array $adIds, array $weights = []): void
    {
        $existing = DB::table(Tables::GROUP_ADS)
            ->where('groupUid', $groupUid)
            ->pluck('weight', 'adId')
            ->mapWithKeys(fn ($w, $id) => [(int) $id => (int) $w])
            ->all();

        $adIds = array_values(array_unique(array_filter(array_map('intval', $adIds))));
        $removed = array_diff(array_keys($existing), $adIds);
        $now = Query::prepareDateForDb(new DateTime);

        if ($removed) {
            DB::table(Tables::GROUP_ADS)->where('groupUid', $groupUid)->whereIn('adId', array_values($removed))->delete();
        }

        $defaults = $adIds
            ? DB::table(Tables::ADS)->whereIn('id', $adIds)->pluck('weight', 'id')->all()
            : [];

        foreach ($adIds as $order => $adId) {
            if (! isset($defaults[$adId])) {
                continue;
            }

            $weight = isset($weights[$adId]) && is_numeric($weights[$adId])
                ? max(0, min(1000, (int) $weights[$adId]))
                : ($existing[$adId] ?? (int) $defaults[$adId]);

            if (array_key_exists($adId, $existing)) {
                DB::table(Tables::GROUP_ADS)->where('groupUid', $groupUid)->where('adId', $adId)
                    ->update(['weight' => $weight, 'sortOrder' => $order, 'dateUpdated' => $now]);
            } else {
                DB::table(Tables::GROUP_ADS)->insert([
                    'groupUid' => $groupUid,
                    'adId' => $adId,
                    'weight' => $weight,
                    'sortOrder' => $order,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => (string) Str::uuid(),
                ]);
            }
        }

        $this->groupMemo = [];
    }

    /**
     * A group's ads in the group's order, each carrying its weight in `groupWeight`. Every status:
     * the caller decides what may serve.
     *
     * @return Ad[]
     */
    public function getGroupAds(string $groupUid): array
    {
        if (! isset($this->groupMemo[$groupUid])) {
            $this->groupMemo[$groupUid] = Ad::find()
                ->group($groupUid)
                ->status(null)
                ->orderBy('addi_group_ads.sortOrder')
                ->orderBy('elements.id')
                ->all();
        }

        return $this->groupMemo[$groupUid];
    }

    public function resetMemo(): void
    {
        $this->groupMemo = [];
    }

    /** Membership rows whose group no longer exists in project config. */
    public function deleteOrphanedMemberships(): int
    {
        $uids = array_map(static fn ($g) => (string) $g->uid, app(Groups::class)->getAllGroups());

        return DB::table(Tables::GROUP_ADS)
            ->when($uids !== [], fn ($q) => $q->whereNotIn('groupUid', $uids))
            ->delete();
    }

    public function newHandleFor(string $title): string
    {
        $handle = Str::slug(Str::ascii($title));
        $handle = preg_replace('/[^a-z0-9\-]/', '', $handle) ?: 'ad';
        $handle = trim((string) preg_replace('/-+/', '-', $handle), '-') ?: 'ad';

        if (! preg_match('/^[a-z]/', $handle)) {
            $handle = 'ad-'.$handle;
        }

        return $this->uniqueHandle($handle);
    }
}
