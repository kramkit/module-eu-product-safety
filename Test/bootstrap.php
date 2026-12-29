<?php
declare(strict_types=1);

use Composer\Autoload\ClassLoader;

/** @var ClassLoader $loader */
$loader = require getcwd() . '/vendor/autoload.php';
$loader->addPsr4('KramKit\\EuProductSafety\\', dirname(__DIR__));
require_once getcwd() . '/vendor/magento/framework/Phrase/__.php';
