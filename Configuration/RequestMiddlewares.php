<?php
declare(strict_types=1);

return ['frontend' => ['webconsulting/poppy' => [
    'target' => \Webconsulting\Poppy\Middleware\PoppyMiddleware::class,
    'after' => ['typo3/cms-frontend/site', 'typo3/cms-frontend/maintenance-mode'],
    'before' => ['typo3/cms-frontend/base-redirect-resolver'],
]]];
