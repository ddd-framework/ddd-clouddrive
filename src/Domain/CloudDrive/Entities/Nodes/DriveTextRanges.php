<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The highlighted parts of a search hit's name or passage, in text order, without overlaps
 *
 * @property DriveTextRange[] $elements
 * @method DriveTextRange[] getElements()
 * @method DriveTextRange|null getByUniqueKey(string $uniqueKey)
 */
class DriveTextRanges extends ObjectSet
{
    /** A token shorter than this is matched as a whole word only (never inside a longer word) */
    public const int MIN_INNER_MATCH_CHARACTERS = 3;

    /**
     * The words of `$text` that hold a query word, as ranges in UTF-16 code units: a word matches when its folded form
     * (lower case, Latin, no accents: {@see DriveNode::foldName()}) starts with a folded query token (`augen` for
     * `auge`), with `$matchesInsideWords` also when it holds one anywhere (a name search matches inside names:
     * `Lernkarten` for `karten`). The whole word is highlighted. Ranges in text order, without overlaps.
     *
     * @param string[] $foldedQueryTokens folded query words (`DriveSparseTextEncoder::findQueryContentTokens()`)
     */
    public static function findWordRanges(string $text, array $foldedQueryTokens, bool $matchesInsideWords = false): static
    {
        $driveTextRanges = new static();
        $foldedQueryTokens = array_values(array_filter(array_map('strval', $foldedQueryTokens), static fn (string $token): bool => $token !== ''));
        if ($text === '' || $foldedQueryTokens === [] || preg_match_all('/[\p{L}\p{N}]+/u', $text, $wordMatches, PREG_OFFSET_CAPTURE) === false) {
            return $driveTextRanges;
        }
        foreach ($wordMatches[0] as [$word, $byteOffset]) {
            $foldedWord = (string)preg_replace('/[^a-z0-9]+/', '', DriveNode::foldName($word));
            if ($foldedWord === '') {
                continue;
            }
            foreach ($foldedQueryTokens as $foldedQueryToken) {
                $isMatch = str_starts_with($foldedWord, $foldedQueryToken)
                    || ($matchesInsideWords && strlen($foldedQueryToken) >= self::MIN_INNER_MATCH_CHARACTERS && str_contains($foldedWord, $foldedQueryToken));
                if ($isMatch) {
                    $driveTextRange = DriveTextRange::create(static::countUtf16CodeUnits(substr($text, 0, $byteOffset)), static::countUtf16CodeUnits($word));
                    $driveTextRanges->add($driveTextRange);
                    break;
                }
            }
        }
        return $driveTextRanges;
    }

    /** The length of a UTF-8 string in UTF-16 code units (a JavaScript string's `length`) */
    public static function countUtf16CodeUnits(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        return intdiv(strlen((string)mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
