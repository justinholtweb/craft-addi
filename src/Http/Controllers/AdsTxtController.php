<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers;

use Illuminate\Http\Response;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\AdsTxt;

/**
 * `/ads.txt`, as plain text. A 404 while ads.txt is switched off, as in Addi 5.
 */
class AdsTxtController
{
    public function __invoke(AdsTxt $adsTxt): Response
    {
        if (! Plugin::getInstance()->getSettings()->adsTxtEnabled) {
            abort(404);
        }

        return response($adsTxt->content(), 200)->withHeaders([
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
