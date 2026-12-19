<?php

declare(strict_types=1);

use JustinHoltWeb\Addi\Services\Tokens;

beforeEach(function () {
    $this->tokens = new Tokens(['base64:test-key']);
});

it('round-trips each kind', function () {
    expect($this->tokens->verifyHit($this->tokens->impression(12, 1, ''), Tokens::KIND_IMPRESSION))
        ->toBe(['adId' => 12, 'siteId' => 1, 'placementUid' => ''])
        ->and($this->tokens->verifyReport($this->tokens->report(3, 'abc')))->toBe(['advertiserId' => 3, 'reportKey' => 'abc'])
        ->and($this->tokens->verifySlot($this->tokens->slot('', 1, [4, 5], [6], 'grid'))['adIds'])->toBe([4, 5]);
});

it('never lets one kind stand in for another', function () {
    $impression = $this->tokens->impression(12, 1);
    $click = $this->tokens->click(12, 1);

    expect($this->tokens->verifyHit($impression, Tokens::KIND_CLICK))->toBeNull()
        ->and($this->tokens->verifyHit($click, Tokens::KIND_IMPRESSION))->toBeNull()
        ->and($this->tokens->verifySlot($click))->toBeNull()
        ->and($this->tokens->verifyReport($impression))->toBeNull();
});

it('rejects altered tokens and other keys', function () {
    $token = $this->tokens->click(12, 1);
    $payload = Tokens::decode($token);
    $forged = Tokens::encode(substr((string) $payload, 0, 64).'c|13|1|');

    expect($this->tokens->verifyHit($forged, Tokens::KIND_CLICK))->toBeNull()
        ->and(new Tokens(['other-key'])->verifyHit($token, Tokens::KIND_CLICK))->toBeNull()
        ->and($this->tokens->verifyHit('not a token!', Tokens::KIND_CLICK))->toBeNull()
        ->and($this->tokens->verifyHit('', Tokens::KIND_CLICK))->toBeNull();
});

it('keeps the Craft 5 hashData format and accepts the legacy key', function () {
    $legacyKey = 'craft5-security-key';
    $data = 'i|12|1|';
    $craft5 = Tokens::encode(hash_hmac('sha256', $data, $legacyKey).$data);

    expect(new Tokens(['app-key', $legacyKey])->verifyHit($craft5, Tokens::KIND_IMPRESSION))
        ->toBe(['adId' => 12, 'siteId' => 1, 'placementUid' => ''])
        ->and(new Tokens(['app-key'])->verifyHit($craft5, Tokens::KIND_IMPRESSION))->toBeNull();
});

it('refuses malformed hit claims', function () {
    expect($this->tokens->verifyHit($this->tokens->sign('i', ['0', '1', '']), 'i'))->toBeNull()
        ->and($this->tokens->verifyHit($this->tokens->sign('i', ['1', '1', 'not-a-uid']), 'i'))->toBeNull();
});

it('refuses a separator inside a part', function () {
    $this->tokens->sign('i', ['a|b']);
})->throws(InvalidArgumentException::class);
