<?php
declare(strict_types=1);

namespace WinCalend;

use RuntimeException;

/** A escala mudou entre a pergunta e a confirmação. */
final class ConflictException extends RuntimeException
{
    public function __construct(public readonly ?array $current)
    {
        parent::__construct('A escala mudou enquanto você respondia.');
    }
}
