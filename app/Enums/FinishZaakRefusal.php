<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why finishing or withdrawing a zaak was not started.
 */
enum FinishZaakRefusal: string
{
    /** Another request is finishing or withdrawing the same zaak right now. */
    case InProgress = 'in_progress';

    /** The zaak was finished or withdrawn in the meantime. */
    case AlreadyClosed = 'already_closed';

    /** The zaaksysteem already closed the zaak (it has an einddatum). */
    case ClosedInZaaksysteem = 'closed_in_zaaksysteem';

    /** The zaaksysteem already holds a resultaat of another type. */
    case OtherResultaat = 'other_resultaat';
}
