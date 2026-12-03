<?php

declare(strict_types=1);

use craft\ecs\SetList;
use Symplify\EasyCodingStandard\Config\ECSConfig;

return static function(ECSConfig $ecsConfig): void {
    $ecsConfig->paths([
        __DIR__ . '/src',
        __FILE__,
    ]);

    // Craft's compiled templates and other runtime files from test runs
    $ecsConfig->skip([
        __DIR__ . '/tests/_craft/storage',
    ]);

    $ecsConfig->parallel();
    $ecsConfig->sets([
        SetList::CRAFT_CMS_4,
    ]);
};
