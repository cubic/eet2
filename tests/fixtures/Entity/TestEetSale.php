<?php

declare(strict_types=1);

namespace Eet2Tests\Entity;

use Doctrine\ORM\Mapping as ORM;
use Eet2\Bridges\Doctrine\SaleEntity;


#[ORM\Entity]
#[ORM\Table(name: 'eet_sale')]
class TestEetSale extends SaleEntity
{
	#[ORM\Column(nullable: true)]
	public ?string $note = null;
}
