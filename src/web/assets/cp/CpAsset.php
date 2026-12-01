<?php

declare(strict_types=1);

namespace justinholtweb\addi\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * The control panel's styling and the small amount of behaviour the edit screens need.
 */
class CpAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CraftCpAsset::class];
        $this->css = ['addi-cp.css'];
        $this->js = ['addi-cp.js'];

        parent::init();
    }
}
