<?php
/**
 * Switches Addi's edition for an HTTP run:  php _edition.php lite|pro
 *
 * `plugin/switch-edition` is not a Craft command, and a console switch does not reach web requests
 * until the YAML is written — so this does both, retrying while the shared project config is
 * locked by another session.
 */
require '/var/www/html/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$edition = $argv[1] ?? '';

if (!in_array($edition, ['lite', 'pro'], true)) {
    fwrite(STDERR, "usage: php _edition.php lite|pro\n");
    exit(2);
}

for ($i = 0; $i < 30; $i++) {
    try {
        Craft::$app->getPlugins()->switchEdition('addi', $edition);
        $config = Craft::$app->getProjectConfig();
        $config->saveModifiedConfigData();
        $config->writeYamlFiles(true);
        echo 'addi edition: ' . $config->get('plugins.addi.edition', true) . "\n";
        exit(0);
    } catch (Throwable $e) {
        usleep(1000000);
        Craft::$app->getProjectConfig()->reset();
    }
}

fwrite(STDERR, 'Could not switch: ' . $e->getMessage() . "\n");
exit(1);
