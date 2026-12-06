<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Service;

/** An account mutation must not overtake an unfinished avatar creation. */
final class UserAvatarBusy extends \DomainException
{
}
