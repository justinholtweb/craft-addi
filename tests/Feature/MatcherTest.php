<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Sites;
use JustinHoltWeb\Addi\Models\Context;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Models\Targeting;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Matcher;

function addiContext(string $uri = 'blog/post', array $query = [], ?string $country = null, mixed $user = null, bool $userKnown = true): Context
{
    $site = Sites::getPrimarySite();

    return new Context((int) $site->id, (string) $site->uid, $uri, null, $query, $country, $user, $userKnown);
}

it('decides page rules at render', function () {
    $matcher = app(Matcher::class);

    expect($matcher->pageMatches(Targeting::fromArray(['pages' => 'home']), addiContext(''), true))->toBeTrue()
        ->and($matcher->pageMatches(Targeting::fromArray(['pages' => 'home']), addiContext('about'), true))->toBeFalse()
        ->and($matcher->pageMatches(Targeting::fromArray(['pages' => 'include', 'uriInclude' => "blog/*\nnews"]), addiContext(), true))->toBeTrue()
        ->and($matcher->pageMatches(Targeting::fromArray(['uriExclude' => ['blog/*']]), addiContext(), true))->toBeFalse()
        ->and($matcher->pageMatches(Targeting::fromArray(['siteUids' => ['nope']]), addiContext(), true))->toBeFalse()
        ->and($matcher->pageMatches(Targeting::fromArray(['queryParams' => ['utm=x']]), addiContext(query: ['utm' => 'x']), true))->toBeTrue()
        ->and($matcher->pageMatches(Targeting::fromArray(['queryParams' => ['utm=x']]), addiContext(), true))->toBeFalse();
});

it('decides account rules, and only on Pro', function () {
    $matcher = app(Matcher::class);
    $members = Targeting::fromArray(['auth' => 'members']);
    $uk = Targeting::fromArray(['countries' => 'gb']);

    expect($matcher->accountMatches($members, addiContext(), true))->toBeFalse()
        ->and($matcher->accountMatches($members, addiContext(user: $this->admin()), true))->toBeTrue()
        ->and($matcher->accountMatches($uk, addiContext(country: 'GB'), true))->toBeTrue()
        ->and($matcher->accountMatches($uk, addiContext(country: 'US'), true))->toBeFalse()
        ->and($matcher->accountMatches($members, addiContext(), false))->toBeTrue();
});

it('fails closed on Lite: Pro-targeted and network ads stop serving', function () {
    $plain = $this->htmlAd('plain');
    $targeted = $this->htmlAd('targeted', ['targeting' => ['languages' => 'de']]);
    $group = $this->group('mixed', [$plain, $targeted]);
    $matcher = app(Matcher::class);

    $ids = fn () => array_map(fn ($c) => $c['ad']->id, $matcher->candidates(Placement::ITEM_GROUP, $group->uid, addiContext()));

    expect($ids())->toBe([$plain->id, $targeted->id]);

    $this->useEdition(Plugin::EDITION_LITE);
    expect($ids())->toBe([$plain->id]);

    $sticky = $this->placement('sticky', $group, ['type' => Placement::TYPE_STICKY]);
    expect($matcher->placementServes($sticky, addiContext()))->toBeFalse();
});

it('leaves disabled, scheduled, expired and exhausted ads out', function () {
    $live = $this->htmlAd('live');
    $off = $this->htmlAd('off', ['enabled' => false]);
    $later = $this->htmlAd('later', ['startDate' => new DateTime('+1 day')]);
    $over = $this->htmlAd('over', ['startDate' => new DateTime('-2 days'), 'endDate' => new DateTime('-1 day')]);
    $group = $this->group('statuses', [$live, $off, $later, $over]);

    $ids = array_map(fn ($c) => $c['ad']->id, app(Matcher::class)->candidates(Placement::ITEM_GROUP, $group->uid, addiContext()));

    expect($ids)->toBe([$live->id])
        ->and($later->getStatus())->toBe('pending')
        ->and($over->getStatus())->toBe('expired');
});
