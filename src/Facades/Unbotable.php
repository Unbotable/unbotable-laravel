<?php

namespace Unbotable\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Unbotable\Laravel\Services\TokenValidator;

/**
 * @method static array<string, mixed>|null verify(string $token)
 */
class Unbotable extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return TokenValidator::class;
    }
}
