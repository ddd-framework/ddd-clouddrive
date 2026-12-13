<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The files of a search's place whose content the index cannot read yet (they are found by their name only), split by
 * why: scanned PDFs without a text layer that OCR did not read, and pictures without description, tags or machine
 * caption. The request filter `unreadable` ({@see KINDS}) lists them.
 */
class DriveSearchUnreadableFiles extends ValueObject
{
    /** PDFs without a text layer that OCR did not read (yet) */
    public const string KIND_SCANNED_PDF = 'SCANNED_PDF';

    /** Pictures without description, tags or machine caption */
    public const string KIND_PICTURE_WITHOUT_DESCRIPTION = 'PICTURE_WITHOUT_DESCRIPTION';

    /** @var string[] The values of the request filter `unreadable` */
    public const array KINDS = [self::KIND_SCANNED_PDF, self::KIND_PICTURE_WITHOUT_DESCRIPTION];

    /** @var int Every unreadable file of the place (the sum of the two counts) */
    public int $totalCount = 0;

    /** @var int Scanned PDFs without text ({@see KIND_SCANNED_PDF}) */
    public int $scannedPdfCount = 0;

    /** @var int Pictures without description, tags or caption ({@see KIND_PICTURE_WITHOUT_DESCRIPTION}) */
    public int $pictureWithoutDescriptionCount = 0;

    public static function create(int $scannedPdfCount, int $pictureWithoutDescriptionCount): static
    {
        $driveSearchUnreadableFiles = new static();
        $driveSearchUnreadableFiles->scannedPdfCount = max(0, $scannedPdfCount);
        $driveSearchUnreadableFiles->pictureWithoutDescriptionCount = max(0, $pictureWithoutDescriptionCount);
        $driveSearchUnreadableFiles->totalCount = $driveSearchUnreadableFiles->scannedPdfCount + $driveSearchUnreadableFiles->pictureWithoutDescriptionCount;
        return $driveSearchUnreadableFiles;
    }

    /**
     * The kinds of a comma list (upper case, each once)
     *
     * @return string[]
     * @throws BadRequestException an unknown kind
     */
    public static function parseKinds(?string $kindsText): array
    {
        $kinds = [];
        foreach (explode(',', (string)$kindsText) as $kind) {
            $kind = strtoupper(trim($kind));
            if ($kind === '') {
                continue;
            }
            if (!in_array($kind, self::KINDS, true)) {
                throw new BadRequestException(sprintf('Unknown unreadable kind "%s"; one of %s.', mb_substr($kind, 0, 40), implode(', ', self::KINDS)));
            }
            $kinds[] = $kind;
        }
        return array_values(array_unique($kinds));
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
