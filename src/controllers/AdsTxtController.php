<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use craft\web\Controller;
use justinholtweb\addi\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * `/ads.txt`, as plain text.
 */
class AdsTxtController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->getSettings()->adsTxtEnabled) {
            throw new NotFoundHttpException();
        }

        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->content = $plugin->adsTxt->content();
        $response->getHeaders()->set('content-type', 'text/plain; charset=utf-8');
        $response->getHeaders()->set('cache-control', 'public, max-age=3600');

        return $response;
    }
}
