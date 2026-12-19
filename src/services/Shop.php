<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\elements\Asset;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\web\View;
use DateInterval;
use DateTime;
use justinholtweb\addi\commerce\AdPackage;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Advertiser;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\Plugin;
use Throwable;

/**
 * Selling ads through Craft Commerce (Pro).
 *
 * The flow, end to end:
 *
 * 1. A buyer adds an {@see AdPackage} to the cart with the link the ad goes to.
 * 2. When the order completes, {@see fulfil()} makes (or finds, by email) the buyer's advertiser,
 *    and a booked image ad: the package's caps times the quantity, its group, the buyer's link —
 *    **disabled and awaiting its creative**. Fulfilment is keyed on the line item, so a replayed
 *    "order complete" never books twice.
 * 3. The buyer is emailed a private upload link ({@see creativeUrl()}). The upload is checked
 *    (type, size, dimensions) and stored as an asset in the configured volume.
 * 4. The ad stays disabled until an admin enables it — unless the package auto-approves, in which
 *    case it starts serving. Either way the admins named in settings hear about it.
 *
 * Image ads only, by design: code is an administrator's privilege (decision 4 in the plan), and a
 * checkout is the last place to hand it out.
 */
class Shop extends Component
{
    public const CREATIVE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** Whether packages can be sold here: Pro, and Commerce installed and enabled. */
    public function isActive(): bool
    {
        $plugin = Plugin::getInstance();

        return Edition::allowsCommerce($plugin->isPro())
            && Craft::$app->getPlugins()->isPluginEnabled('commerce')
            && class_exists(\craft\commerce\base\Purchasable::class);
    }

    /**
     * Books the ad for one paid line item. Returns the ad, or null when there was nothing to do.
     */
    public function fulfil(\craft\commerce\elements\Order $order, \craft\commerce\models\LineItem $lineItem, AdPackage $package): ?Ad
    {
        if (!$this->isActive()) {
            return null;
        }

        $existing = Ad::find()->status(null)->trashed(null)->where(['addi_ads.lineItemId' => $lineItem->id])->one();

        if ($existing !== null) {
            return $existing;
        }

        $plugin = Plugin::getInstance();
        $options = $lineItem->getOptions();
        $email = (string)$order->getEmail();
        $advertiser = $this->advertiserFor($order, $email);
        $qty = max(1, (int)$lineItem->qty);

        $name = trim((string)($options['addiName'] ?? ''));
        $title = $name !== '' ? $name : Craft::t('addi', '{package} for {who}', [
            'package' => $package->title,
            'who' => $advertiser->name,
        ]);

        $ad = new Ad();
        $ad->title = mb_substr($title, 0, 200);
        $ad->handle = $plugin->ads->newHandleFor($ad->title);
        $ad->type = Ad::TYPE_IMAGE;
        $ad->url = AdPackage::lineItemErrors($options) === [] ? trim((string)$options['addiUrl']) : null;
        $ad->newWindow = true;
        $ad->rel = 'sponsored noopener';
        $ad->width = $package->creativeWidth;
        $ad->height = $package->creativeHeight;
        $ad->maxImpressions = $package->maxImpressions ? $package->maxImpressions * $qty : null;
        $ad->maxClicks = $package->maxClicks ? $package->maxClicks * $qty : null;
        $ad->advertiserId = $advertiser->id;
        $ad->packageId = (int)$package->id;
        $ad->orderId = (int)$order->id;
        $ad->lineItemId = (int)$lineItem->id;
        $ad->awaitingCreative = true;
        $ad->enabled = false;
        $ad->notes = Craft::t('addi', 'Bought on order {ref}.', ['ref' => $order->reference ?: $order->number]);

        $start = trim((string)($options['addiStart'] ?? ''));

        if ($start !== '' && ($date = DateTimeHelper::toDateTime($start . ' 00:00:00', true)) !== false) {
            $ad->startDate = $date;
            $ad->endDate = $package->durationDays ? (clone $date)->add(new DateInterval('P' . $package->durationDays . 'D')) : null;
        }

        if ($package->groupUid && $plugin->groups->getGroupByUid($package->groupUid) !== null) {
            $ad->setGroupWeights([$package->groupUid => $package->groupWeight]);
        }

        if (!Craft::$app->getElements()->saveElement($ad)) {
            Craft::error('Addi could not book the ad for line item ' . $lineItem->id . ': ' . json_encode($ad->getErrors()), Plugin::LOG_CATEGORY);

            return null;
        }

        $this->sendCreativeRequest($ad, $package, $advertiser);

        return $ad;
    }

    /**
     * Emails the buyer their private upload link. Sent on purchase, and again from the CP.
     */
    public function sendCreativeRequest(Ad $ad, ?AdPackage $package = null, ?Advertiser $advertiser = null): bool
    {
        $plugin = Plugin::getInstance();
        $advertiser ??= $ad->advertiserId ? $plugin->advertisers->getAdvertiserById($ad->advertiserId) : null;

        if ($advertiser === null || $advertiser->email === '' || !$this->isActive()) {
            return false;
        }

        $package ??= $ad->packageId ? AdPackage::find()->id($ad->packageId)->status(null)->one() : null;

        return $this->mail($advertiser->email, Craft::t('addi', 'Upload the artwork for your ad'), 'addi/_emails/creative-request', [
            'ad' => $ad,
            'package' => $package,
            'advertiser' => $advertiser,
            'uploadUrl' => $this->creativeUrl($ad, $advertiser),
            'reportUrl' => $plugin->advertisers->reportUrl($advertiser),
        ]);
    }

    public function creativeUrl(Ad $ad, Advertiser $advertiser): string
    {
        return UrlHelper::siteUrl('actions/addi/creative/upload', [
            Tokens::PARAM => Plugin::getInstance()->tokens->creative((int)$ad->id, $advertiser->reportKey),
        ]);
    }

    /**
     * The ad an upload token names, while its key is current and it was bought (never an ad an
     * admin made by hand).
     *
     * @return array{ad: Ad, advertiser: Advertiser}|null
     */
    public function adForCreativeToken(string $token): ?array
    {
        $plugin = Plugin::getInstance();
        $claim = $plugin->tokens->verifyCreative($token);

        if ($claim === null) {
            return null;
        }

        $ad = Ad::find()->id($claim['adId'])->status(null)->one();

        if ($ad === null || !$ad->orderId || !$ad->advertiserId) {
            return null;
        }

        $advertiser = $plugin->advertisers->getAdvertiserById($ad->advertiserId);

        if ($advertiser === null || !hash_equals($advertiser->reportKey, $claim['reportKey'])) {
            return null;
        }

        return ['ad' => $ad, 'advertiser' => $advertiser];
    }

    /**
     * Whether the buyer may still change the creative: only until the ad is first approved.
     * Keyed on {@see Ad::$approvedAt}, never on the current status, so an admin who later
     * disables the ad has taken it down; it does not reopen the upload link.
     */
    public function acceptsCreative(Ad $ad): bool
    {
        return (bool)$ad->orderId && $ad->approvedAt === null;
    }

    /**
     * Checks an upload against the package. Returns errors, empty when it is fine.
     *
     * @return string[]
     */
    public function creativeErrors(string $path, string $filename, ?AdPackage $package): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $errors = [];
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (!in_array($ext, self::CREATIVE_EXTENSIONS, true)) {
            return [Craft::t('addi', 'Upload a JPEG, PNG, GIF or WebP image.')];
        }

        $size = @filesize($path) ?: 0;

        if ($size <= 0 || $size > $settings->creativeMaxKb * 1024) {
            $errors[] = Craft::t('addi', 'The image must be smaller than {kb} KB.', ['kb' => $settings->creativeMaxKb]);
        }

        // The bytes, not the name: an image the browser can decode, of a type we accept.
        $info = @getimagesize($path);

        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return [Craft::t('addi', 'That file is not an image we can use.')];
        }

        if ($package?->creativeWidth && $package->creativeHeight
            && ($info[0] !== $package->creativeWidth || $info[1] !== $package->creativeHeight)) {
            $errors[] = Craft::t('addi', 'The image must be exactly {w}×{h} pixels; this one is {aw}×{ah}.', [
                'w' => $package->creativeWidth,
                'h' => $package->creativeHeight,
                'aw' => $info[0],
                'ah' => $info[1],
            ]);
        }

        return $errors;
    }

    /**
     * Stores an accepted upload and attaches it. Returns errors, empty on success.
     *
     * @return string[]
     */
    public function attachCreative(Ad $ad, string $tempPath, string $filename, string $altText): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $package = $ad->packageId ? AdPackage::find()->id($ad->packageId)->status(null)->one() : null;

        if (!$this->acceptsCreative($ad)) {
            return [Craft::t('addi', 'This ad is already approved. To change it, please contact us.')];
        }

        if ($errors = $this->creativeErrors($tempPath, $filename, $package)) {
            return $errors;
        }

        $volume = $settings->creativeVolumeUid ? Craft::$app->getVolumes()->getVolumeByUid($settings->creativeVolumeUid) : null;

        if ($volume === null) {
            Craft::error('Addi has no creative volume set; a buyer could not upload.', Plugin::LOG_CATEGORY);

            return [Craft::t('addi', 'Uploads are not set up on this site yet. Please contact us.')];
        }

        $assets = Craft::$app->getAssets();
        $folder = $assets->ensureFolderByFullPathAndVolume(trim($settings->creativeFolder, '/'), $volume);

        // Our own name: the buyer's filename is not something to keep.
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $name = AssetsHelper::prepareAssetName('ad-' . $ad->id . '-' . bin2hex(random_bytes(4)) . '.' . $ext);
        $copy = Craft::$app->getPath()->getTempPath() . '/' . $name;
        copy($tempPath, $copy);

        $asset = new Asset();
        $asset->tempFilePath = $copy;
        $asset->filename = $name;
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($volume->id);
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);
        $asset->alt = mb_substr($altText, 0, 255) ?: null;

        try {
            if (!Craft::$app->getElements()->saveElement($asset)) {
                return [Craft::t('addi', 'The image could not be saved.')];
            }
        } catch (Throwable $e) {
            Craft::error('Addi could not store a creative: ' . $e->getMessage(), Plugin::LOG_CATEGORY);

            return [Craft::t('addi', 'The image could not be saved.')];
        } finally {
            if (is_file($copy)) {
                FileHelper::unlink($copy);
            }
        }

        $previous = $ad->assetId;
        $ad->assetId = (int)$asset->id;
        $ad->altText = mb_substr($altText, 0, 255) ?: null;
        $ad->awaitingCreative = false;
        $autoApprove = (bool)$package?->autoApprove;

        if ($autoApprove) {
            $ad->enabled = true;

            if ($ad->startDate === null) {
                $ad->startDate = new DateTime();
                $ad->endDate = $package instanceof AdPackage && $package->durationDays ? (new DateTime())->add(new DateInterval('P' . $package->durationDays . 'D')) : null;
            }
        }

        if (!Craft::$app->getElements()->saveElement($ad)) {
            return [Craft::t('addi', 'The image was received, but the ad could not be updated. Please contact us.')];
        }

        // Only an image Addi stored for this ad: an admin may have pointed it at a library asset.
        if ($previous && $previous !== $ad->assetId
            && ($old = Craft::$app->getAssets()->getAssetById($previous)) !== null
            && str_starts_with((string)$old->filename, 'ad-' . $ad->id . '-')) {
            Craft::$app->getElements()->deleteElement($old);
        }

        foreach ($settings->getOrderNotifyEmails() as $to) {
            $this->mail($to, $autoApprove
                ? Craft::t('addi', 'A bought ad is now live: {title}', ['title' => $ad->title])
                : Craft::t('addi', 'A bought ad is waiting for approval: {title}', ['title' => $ad->title]),
                'addi/_emails/creative-received', [
                    'ad' => $ad,
                    'autoApprove' => $autoApprove,
                    'editUrl' => UrlHelper::cpUrl('addi/ads/' . $ad->id),
                ]);
        }

        return [];
    }

    /**
     * When an admin approves a bought ad with no start date, the booking starts now.
     */
    public function startOnApproval(Ad $ad): void
    {
        if (!$ad->packageId || !$ad->enabled || $ad->startDate !== null || $ad->awaitingCreative || !$this->isActive()) {
            return;
        }

        $package = AdPackage::find()->id($ad->packageId)->status(null)->one();
        $ad->startDate = new DateTime();

        if ($package?->durationDays) {
            $ad->endDate = (new DateTime())->add(new DateInterval('P' . $package->durationDays . 'D'));
        }
    }

    private function advertiserFor(\craft\commerce\elements\Order $order, string $email): Advertiser
    {
        $plugin = Plugin::getInstance();
        $existing = $email !== '' ? $plugin->advertisers->getAdvertiserByEmail($email) : null;

        if ($existing !== null) {
            return $existing;
        }

        $address = $order->getBillingAddress();
        $name = trim((string)($address?->organization ?: $address?->fullName ?: '')) ?: $email;

        $advertiser = new Advertiser();
        $advertiser->name = mb_substr($name !== '' ? $name : Craft::t('addi', 'Customer'), 0, 255);
        $advertiser->email = $email;
        $advertiser->notes = Craft::t('addi', 'Created from order {ref}.', ['ref' => $order->reference ?: $order->number]);
        $plugin->advertisers->saveAdvertiser($advertiser, false);

        return $advertiser;
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function mail(string $to, string $subject, string $template, array $variables): bool
    {
        if ($to === '') {
            return false;
        }

        $view = Craft::$app->getView();
        $variables['siteName'] = Craft::$app->getSystemName();

        try {
            return Craft::$app->getMailer()->compose()
                ->setTo($to)
                ->setSubject($subject)
                ->setHtmlBody($view->renderTemplate($template, $variables, View::TEMPLATE_MODE_CP))
                ->setTextBody($view->renderTemplate($template . '.txt', $variables, View::TEMPLATE_MODE_CP))
                ->send();
        } catch (Throwable $e) {
            Craft::error("Addi could not send “{$subject}”: " . $e->getMessage(), Plugin::LOG_CATEGORY);

            return false;
        }
    }
}
