<?php

use OCA\Pantry\AppInfo\Application;
use OCP\Util;

/* @var array $_ */
$script = $_['script'];
$style = $_['style'];
Util::addScript(Application::APP_ID, Application::JS_DIR . "/$script");
Util::addScript(Application::APP_ID, 'barcode-viewer');
Util::addStyle(Application::APP_ID, Application::CSS_DIR . "/$style");
?>
<div id="pantry-app"></div>
