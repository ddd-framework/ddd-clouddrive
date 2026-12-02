<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Outbox;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveOutboxEntries')]
class DBDriveOutboxEntryModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveOutboxEntry';

	public const string TABLE_NAME = 'DriveOutboxEntries';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry';

	#[ORM\Column(type: 'string')]
	public ?string $method;

	#[ORM\Column(type: 'string')]
	public ?string $path;

	#[ORM\Column(type: 'string')]
	public ?string $body;

	#[ORM\Column(type: 'string')]
	public ?string $operationKey;

	#[ORM\Column(type: 'string')]
	public ?string $contextMode;

	#[ORM\Column(type: 'string')]
	public ?string $principalKey;

	#[ORM\Column(type: 'string')]
	public ?string $contextClaims;

	#[ORM\Column(type: 'integer')]
	public ?int $attempts = 0;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $nextAttemptAt;

	#[ORM\Column(type: 'string')]
	public ?string $lastError;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $createdAt;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $sentAt;

	#[ORM\Column(type: 'string')]
	public ?string $state = 'PENDING';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}
