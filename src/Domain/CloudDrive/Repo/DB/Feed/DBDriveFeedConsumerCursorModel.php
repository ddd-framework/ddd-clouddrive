<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Feed;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveFeedConsumerCursors')]
class DBDriveFeedConsumerCursorModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveFeedConsumerCursor';

	public const string TABLE_NAME = 'DriveFeedConsumerCursors';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumerCursor';

	#[ORM\Column(type: 'string')]
	public ?string $consumerName;

	#[ORM\Column(type: 'string')]
	public ?string $cursor;

	#[ORM\Column(type: 'string')]
	public ?string $epoch;

	#[ORM\Column(type: 'integer')]
	public ?int $handledEvents = 0;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $consumedAt;

	#[ORM\Column(type: 'string')]
	public ?string $failingEventCursor;

	#[ORM\Column(type: 'integer')]
	public ?int $failedAttempts = 0;

	#[ORM\Column(type: 'string')]
	public ?string $haltReasonCode;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $haltedAt;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}
