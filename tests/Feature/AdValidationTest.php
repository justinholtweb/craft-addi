<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;

it('purifies rich content on every save path, keeping {url}', function () {
    $ad = $this->htmlAd('rich', [
        'html' => '<p onclick="x()">Hi <a href="{url}" target="_top" rel="nofollow evil">go</a><script>alert(1)</script><iframe src="https://x"></iframe><img src="javascript:alert(1)"></p>',
    ]);

    expect($ad->html)->toContain('href="{url}"')
        ->not->toContain('onclick')
        ->not->toContain('script')
        ->not->toContain('alert')
        ->not->toContain('iframe')
        ->not->toContain('_top')
        ->toContain('rel="nofollow"');
});

it('keeps long rich content whole', function () {
    $long = '<p>'.str_repeat('word ', 6000).'</p>';
    expect(strlen(app(Ads::class)->purify($long)))->toBeGreaterThan(25000);
});

it('refuses unsafe links and bad handles', function () {
    $ad = new Ad;
    $ad->title = 'Bad';
    $ad->handle = 'Bad Handle';
    $ad->type = Ad::TYPE_HTML;
    $ad->html = '<p>x</p>';
    $ad->url = 'javascript:alert(1)';

    expect(Elements::saveElement($ad))->toBeFalse()
        ->and($ad->errors()->has('url'))->toBeTrue()
        ->and($ad->errors()->has('handle'))->toBeTrue();
});

it('needs an image, valid network settings and sane dates', function () {
    $ad = new Ad;
    $ad->title = 'Network';
    $ad->handle = 'network';
    $ad->type = Ad::TYPE_GAM;
    $ad->setSettings(['unitPath' => 'bad path!', 'sizes' => 'big']);
    $ad->startDate = new DateTime('2026-02-01');
    $ad->endDate = new DateTime('2026-01-01');

    expect(Elements::saveElement($ad))->toBeFalse()
        ->and($ad->errors()->has('settings.unitPath'))->toBeTrue()
        ->and($ad->errors()->has('settings.sizes'))->toBeTrue()
        ->and($ad->errors()->has('endDate'))->toBeTrue();

    $image = new Ad;
    $image->title = 'Image';
    $image->handle = 'image';
    expect(Elements::saveElement($image))->toBeFalse()->and($image->errors()->has('assetId'))->toBeTrue();
});

it('parks a trashed ad’s handle so it can be reused', function () {
    $ad = $this->htmlAd('reuse');
    Elements::deleteElement($ad);
    $again = $this->htmlAd('reuse');

    expect($again->handle)->toBe('reuse');
});

describe('code ads (trust by diff)', function () {
    it('lets console saves with nobody signed in write code', function () {
        expect($this->codeAd('deploy')->code)->toContain('network');
    });

    it('refuses an editor without the permission adding or changing code', function () {
        $existing = $this->codeAd('existing');
        $this->actingAs($this->userWith([Plugin::PERMISSION_VIEW_ADS, Plugin::PERMISSION_MANAGE_ADS]));

        $new = new Ad;
        $new->title = 'Sneaky';
        $new->handle = 'sneaky';
        $new->type = Ad::TYPE_CODE;
        $new->code = '<script>steal()</script>';
        expect(Elements::saveElement($new))->toBeFalse()->and($new->errors()->has('code'))->toBeTrue();

        $existing->code = '<script>steal()</script>';
        expect(Elements::saveElement($existing))->toBeFalse()->and($existing->errors()->has('code'))->toBeTrue();
    });

    it('treats a code ad’s link as code', function () {
        $existing = $this->codeAd('linked');
        $this->actingAs($this->userWith([Plugin::PERMISSION_VIEW_ADS, Plugin::PERMISSION_MANAGE_ADS]));

        $existing->url = 'https://example.com/other';
        expect(Elements::saveElement($existing))->toBeFalse()->and($existing->errors()->has('code'))->toBeTrue();
    });

    it('lets the same editor retitle and reschedule it', function () {
        $existing = $this->codeAd('retitle');
        $editor = $this->userWith([Plugin::PERMISSION_VIEW_ADS, Plugin::PERMISSION_MANAGE_ADS]);
        $this->actingAs($editor);

        $existing->title = 'New title';
        $existing->endDate = new DateTime('+1 year');
        expect(Elements::saveElement($existing))->toBeTrue()
            ->and($existing->canSave($editor))->toBeTrue()
            ->and(new Ad(['type' => Ad::TYPE_CODE])->canSave($editor))->toBeFalse();
    });

    it('lets a user with the permission write code', function () {
        $this->actingAs($this->userWith([Plugin::PERMISSION_VIEW_ADS, Plugin::PERMISSION_MANAGE_ADS, Plugin::PERMISSION_CODE_ADS]));

        expect($this->codeAd('allowed')->id)->toBeInt();
    });
});
