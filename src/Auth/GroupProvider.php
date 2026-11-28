<?php
declare(strict_types=1);

namespace Pdocu\Auth;

interface GroupProvider
{
    /** @return list<string> group distinguished names (or names) the user belongs to */
    public function groupsFor(User $user): array;
}
