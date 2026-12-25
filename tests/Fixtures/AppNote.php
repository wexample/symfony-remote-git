<?php

declare(strict_types=1);

namespace Wexample\SymfonyRemoteGit\Tests\Fixtures;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Wexample\SymfonyHelpers\Entity\AbstractEntity;

/**
 * An entity of the application's own, which a pass has no business with:
 * what a request still holds in the manager when its response leaves.
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_note')]
class AppNote extends AbstractEntity
{
    public function __construct(
        #[ORM\Column(type: Types::STRING, length: 255)]
        public string $title,
    ) {
        parent::__construct();
    }
}
