<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Protocol;

final class ProtocolError extends \RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $status = 400)
    {
        parent::__construct($error);
    }
}
