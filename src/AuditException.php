<?php
declare(strict_types=1);

namespace WinCalend;

use RuntimeException;

/** Falha ao gravar a auditoria: a operação é considerada falha. */
final class AuditException extends RuntimeException
{
}
