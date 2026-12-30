<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Log\Logger;
use Yiisoft\Log\Target\File\FileTarget;

/** @var array $params */

// To runtime/logs/app.log, as the Symfony app logs to var/log: the commands' output stays what the other apps print.
return [
    LoggerInterface::class => static fn(Aliases $aliases): LoggerInterface => new Logger([
        new FileTarget($aliases->get('@runtime/logs/app.log'))->setLevels([
            LogLevel::EMERGENCY,
            LogLevel::ALERT,
            LogLevel::CRITICAL,
            LogLevel::ERROR,
            LogLevel::WARNING,
            LogLevel::NOTICE,
            LogLevel::INFO,
        ]),
    ]),
];
