<?php

declare(strict_types=1);

namespace app\aipaper\service;

final class PaperException extends \RuntimeException
{
    public function __construct(public readonly string $codeName, string $message)
    {
        parent::__construct($message);
    }
}
