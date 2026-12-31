<?php

// PHPStan's bootstrap: Craft's own class, which no autoloader knows. QSHOP_STAN_SITE is the test site.
$vendor = getenv('QSHOP_STAN_SITE') . '/vendor';
require_once "$vendor/yiisoft/yii2/Yii.php";
if (is_dir("$vendor/craftcms/yii2-adapter")) {
    require_once "$vendor/craftcms/yii2-adapter/legacy/Craft.php";
    (new CraftCms\Yii2Adapter\ClassAliases())->register();
} else {
    require_once "$vendor/craftcms/cms/src/Craft.php";
}
