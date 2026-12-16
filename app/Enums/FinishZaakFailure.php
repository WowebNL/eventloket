<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a zaak stands after the chain that was to close it failed and the
 * zaak was read again from its zaaksysteem.
 */
enum FinishZaakFailure: string
{
    /** Still open in the zaaksysteem: open again locally, so it can be closed once more. */
    case Reopened = 'reopened';

    /** Closed in the zaaksysteem (einddatum set); a step after that, such as the mail, failed. */
    case Closed = 'closed';

    /** A resultaat in the zaaksysteem, but no final status: closed locally, open there. */
    case HalfClosed = 'half_closed';

    /** The zaak could not be read again; it keeps the placeholder. */
    case Unread = 'unread';
}
