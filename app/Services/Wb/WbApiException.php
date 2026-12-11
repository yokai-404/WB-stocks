<?php

declare(strict_types=1);

namespace App\Services\Wb;

use RuntimeException;

/** Ошибка, после которой проход продолжать нельзя (токен, склад, Content API). */
final class WbApiException extends RuntimeException
{
}
