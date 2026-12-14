<?php

declare(strict_types=1);

namespace Modules\Identity\Contracts;

/** A support agent or administrator, as other modules may see them (no Eloquent objects leave Identity). */
final readonly class StaffMember
{
    public function __construct(
        public string $id,
        public string $role,
        public string $name,
        public string $email,
    ) {}
}
