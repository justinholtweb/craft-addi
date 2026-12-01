<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use HTMLPurifier;
use HTMLPurifier_Config;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\Table;

/**
 * Ads: the handle authority, group membership, purification and the code permission.
 */
class Ads extends Component
{
    /**
     * What `{url}` becomes while HTML Purifier looks at it. Purifier would otherwise rewrite a
     * brace-delimited href; `.invalid` is reserved, so it can never be a real link.
     */
    public const URL_SENTINEL = 'https://addi.invalid/click';

    /** @var array<string, Ad[]> */
    private array $groupMemo = [];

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
     * Asked of an element query, not the table: a trashed ad keeps its row, and its handle is
     * parked rather than held.
     */
    public function handleIsTaken(string $handle, ?int $exceptId = null): bool
    {
        $query = Ad::find()->handle(Db::escapeParam($handle))->status(null);

        if ($exceptId) {
            $query->id(['not', $exceptId]);
        }

        return $query->exists();
    }

    public function uniqueHandle(string $handle, ?int $exceptId = null): string
    {
        $i = 2;
        $candidate = $handle;

        while ($this->handleIsTaken($candidate, $exceptId)) {
            $candidate = $handle . '-' . $i++;
        }

        return $candidate;
    }

    /**
     * Whether whoever is saving may add or change script.
     *
     * A signed-in user is held to their permission wherever the save comes from — including a
     * console script that set an identity. With nobody signed in, a console request is a deploy,
     * not a person, and is trusted; a web request is refused (no anonymous path should ever reach
     * an ad save, and if one does it must not be able to write script).
     */
    public function currentUserMayWriteCode(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        if ($user !== null) {
            return $user->can(Plugin::PERMISSION_CODE_ADS);
        }

        return Craft::$app->getRequest()->getIsConsoleRequest();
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

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.SerializerPath', Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'addi-purifier');
        $config->set('HTML.Allowed', 'p,br,strong,b,em,i,u,s,span[class],div[class],a[href|title|target|rel|class],img[src|alt|width|height|class],ul,ol,li,small,h2,h3,h4,blockquote');
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('Attr.AllowedRel', ['noopener', 'noreferrer', 'nofollow', 'sponsored']);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);

        $path = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'addi-purifier';

        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }

        $clean = (new HTMLPurifier($config))->purify($html);

        return str_replace(self::URL_SENTINEL, Ad::URL_PLACEHOLDER, $clean);
    }

    // Group membership
    // -------------------------------------------------------------------------

    /** @return array<string, int> groupUid => weight */
    public function getGroupWeightsForAd(int $adId): array
    {
        return array_map('intval', (new Query())
            ->select(['weight'])
            ->from(Table::GROUP_ADS)
            ->where(['adId' => $adId])
            ->indexBy('groupUid')
            ->column());
    }

    /**
     * Sets which groups an ad is in, and its weight in each. A group the ad is newly added to puts
     * it at the end of that group's order.
     *
     * @param array<string, int> $weights groupUid => weight
     */
    public function saveGroupWeights(int $adId, array $weights): void
    {
        $existing = $this->getGroupWeightsForAd($adId);

        $removed = array_diff(array_keys($existing), array_keys($weights));

        if ($removed) {
            Db::delete(Table::GROUP_ADS, ['adId' => $adId, 'groupUid' => array_values($removed)]);
        }

        foreach ($weights as $groupUid => $weight) {
            if (array_key_exists($groupUid, $existing)) {
                if ($existing[$groupUid] !== $weight) {
                    Db::update(Table::GROUP_ADS, ['weight' => $weight], ['adId' => $adId, 'groupUid' => $groupUid]);
                }

                continue;
            }

            $next = (int)(new Query())->from(Table::GROUP_ADS)->where(['groupUid' => $groupUid])->max('sortOrder') + 1;

            Db::insert(Table::GROUP_ADS, [
                'groupUid' => $groupUid,
                'adId' => $adId,
                'weight' => $weight,
                'sortOrder' => $next,
            ]);
        }

        $this->groupMemo = [];
    }

    /**
     * Replaces a group's members, in order — the group screen's save.
     *
     * @param int[] $adIds In display order.
     * @param array<int, mixed> $weights adId => weight; members without one keep theirs, or take the
     *                                 ad's default.
     */
    public function setGroupMembers(string $groupUid, array $adIds, array $weights = []): void
    {
        $existing = array_map('intval', (new Query())
            ->select(['weight'])
            ->from(Table::GROUP_ADS)
            ->where(['groupUid' => $groupUid])
            ->indexBy('adId')
            ->column());

        $adIds = array_values(array_unique(array_filter(array_map('intval', $adIds))));
        $removed = array_diff(array_map('intval', array_keys($existing)), $adIds);

        if ($removed) {
            Db::delete(Table::GROUP_ADS, ['groupUid' => $groupUid, 'adId' => array_values($removed)]);
        }

        $defaults = $adIds ? (new Query())->select(['weight'])->from(Table::ADS)->where(['id' => $adIds])->indexBy('id')->column() : [];

        foreach ($adIds as $order => $adId) {
            if (!isset($defaults[$adId])) {
                continue;
            }

            $weight = isset($weights[$adId]) && is_numeric($weights[$adId])
                ? max(0, min(1000, (int)$weights[$adId]))
                : ($existing[$adId] ?? (int)$defaults[$adId]);

            Db::upsert(Table::GROUP_ADS, [
                'groupUid' => $groupUid,
                'adId' => $adId,
                'weight' => $weight,
                'sortOrder' => $order,
            ], [
                'weight' => $weight,
                'sortOrder' => $order,
            ]);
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
        if (!isset($this->groupMemo[$groupUid])) {
            $this->groupMemo[$groupUid] = Ad::find()
                ->group($groupUid)
                ->status(null)
                ->orderBy(['addi_group_ads.sortOrder' => SORT_ASC, 'elements.id' => SORT_ASC])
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
        $uids = array_map(static fn($g) => $g->uid, Plugin::getInstance()->groups->getAllGroups());

        return Db::delete(Table::GROUP_ADS, $uids ? ['not in', 'groupUid', $uids] : '');
    }

    public function newHandleFor(string $title): string
    {
        $handle = strtolower(StringHelper::toKebabCase(StringHelper::toAscii($title)));
        $handle = preg_replace('/[^a-z0-9\-]/', '', $handle) ?: 'ad';

        if (!preg_match('/^[a-z]/', $handle)) {
            $handle = 'ad-' . $handle;
        }

        return $this->uniqueHandle($handle);
    }
}
