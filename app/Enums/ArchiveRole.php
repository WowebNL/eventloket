<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * An archive right a municipality user holds in one municipality, next to
 * their regular role. It lives on the municipality_user pivot, so a reviewer
 * can also be the archive coordinator of their municipality without losing
 * the reviewer role. A user holds at most one archive right per municipality:
 * compiling a destruction list and approving it are deliberately separate.
 */
enum ArchiveRole: string implements HasLabel
{
    case Coordinator = 'coordinator';
    case Reviewer = 'reviewer';

    public function getLabel(): string
    {
        return __("enums/archive_role.{$this->value}.label");
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->getLabel();
        }

        return $options;
    }
}
