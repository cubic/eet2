<?php

declare(strict_types=1);

namespace Eet2Tests\Entity;

use Doctrine\ORM\Mapping as ORM;
use Eet2\Bridges\Doctrine\AttemptEntity;


#[ORM\Entity]
#[ORM\Table(name: 'eet_attempt')]
class TestEetAttempt extends AttemptEntity
{
}
