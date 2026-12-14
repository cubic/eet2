<?php

declare(strict_types=1);

namespace Eet2\Bridges\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Eet2\Queue\Attempt;
use function mb_substr;


/**
 * Mapping of the audit record of one attempt to send a sale. Create an entity in your application that extends
 * this class:
 *
 *     #[ORM\Entity]
 *     #[ORM\Table(name: 'eet_attempt')]
 *     class EetAttempt extends Eet2\Bridges\Doctrine\AttemptEntity {}
 */
UtcDateTimeType::register(); // the mapping below refers to the type

#[ORM\MappedSuperclass]
#[ORM\Index(columns: ['sale_id'])]
#[ORM\Index(columns: ['sent_at'])]
abstract class AttemptEntity
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::INTEGER)]
	protected ?int $id = null;

	/** ID of the sale entity */
	#[ORM\Column(name: 'sale_id', type: Types::INTEGER)]
	protected int $saleId;

	#[ORM\Column(type: Types::STRING, length: 36)]
	protected string $uuid;

	#[ORM\Column(name: 'sent_at', type: UtcDateTimeType::Name)]
	protected \DateTimeImmutable $sentAt;

	#[ORM\Column(name: 'first_attempt', type: Types::BOOLEAN)]
	protected bool $firstAttempt;

	#[ORM\Column(type: Types::STRING, length: 10)]
	protected string $result;

	#[ORM\Column(type: Types::INTEGER, nullable: true)]
	protected ?int $code = null;

	#[ORM\Column(type: Types::STRING, length: 500, nullable: true)]
	protected ?string $message = null;

	#[ORM\Column(name: 'transaction_id', type: Types::STRING, length: 64, nullable: true)]
	protected ?string $transactionId = null;

	#[ORM\Column(name: 'http_status', type: Types::SMALLINT, nullable: true)]
	protected ?int $httpStatus = null;

	/** seconds */
	#[ORM\Column(type: Types::FLOAT, nullable: true)]
	protected ?float $duration = null;

	#[ORM\Column(name: 'request_xml', type: Types::TEXT, nullable: true)]
	protected ?string $requestXml = null;

	#[ORM\Column(name: 'response_xml', type: Types::TEXT, nullable: true)]
	protected ?string $responseXml = null;


	/**
	 * @internal
	 */
	public function apply(Attempt $attempt): void
	{
		$this->saleId = $attempt->saleId;
		$this->uuid = $attempt->uuid;
		$this->sentAt = SaleEntity::toStorage($attempt->sentAt);
		$this->firstAttempt = $attempt->firstAttempt;
		$this->result = $attempt->result;
		$this->code = $attempt->code;
		$this->message = $attempt->message === null ? null : mb_substr($attempt->message, 0, 500);
		$this->transactionId = $attempt->transactionId;
		$this->httpStatus = $attempt->httpStatus;
		$this->duration = $attempt->duration;
		$this->requestXml = $attempt->requestXml;
		$this->responseXml = $attempt->responseXml;
	}


	public function toAttempt(): Attempt
	{
		return new Attempt(
			$this->saleId,
			$this->uuid,
			SaleEntity::fromStorage($this->sentAt),
			$this->firstAttempt,
			$this->result,
			$this->code,
			$this->message,
			$this->transactionId,
			$this->httpStatus,
			$this->duration,
			$this->requestXml,
			$this->responseXml,
		);
	}


	public function getId(): ?int
	{
		return $this->id;
	}


	public function getSaleId(): int
	{
		return $this->saleId;
	}
}
