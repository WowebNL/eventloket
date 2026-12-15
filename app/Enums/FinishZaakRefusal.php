<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why finishing or withdrawing a zaak was not started.
 */
enum FinishZaakRefusal
{
    /** Another request is finishing or withdrawing the same zaak right now. */
    case InProgress;

    /** The zaak was finished or withdrawn in the meantime. */
    case AlreadyClosed;
}
