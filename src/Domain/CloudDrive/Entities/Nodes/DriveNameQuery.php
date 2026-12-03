<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The words of a name search with their stem-tolerant match, for file NAMES only (content search is not touched).
 *
 * A word matches a name exactly when the folded name holds it (as the node search does). A word of at least
 * {@see MINIMUM_STEM_LENGTH} letters also matches a word of the name that starts the same: a common start of at least
 * five letters after which each side ends, ends in an inflection ending (`en`, `e`, `s` …) or goes on into a further
 * part of a compound (four letters or more). So "Fahrtdaten" finds `fahrten-gross.csv` (fahrt|daten, fahrt|en) and
 * "Rechnungen" finds `Rechnung 03.pdf`, while "Vertrag" does not find "Vertrieb" (vertr|ag, vertr|ieb) and a short
 * word never matches by stem. Every word must match; exact words weigh more, so exact hits sort first.
 */
class DriveNameQuery extends ValueObject
{
    public const int MINIMUM_STEM_LENGTH = 5;

    /** @var int A rest after the common start this long is a further part of a compound */
    public const int MINIMUM_COMPOUND_PART_LENGTH = 4;

    /** @var string[] Rests after the common start that only inflect the word (folded, German and English) */
    public const array INFLECTION_ENDINGS = ['', 'e', 'n', 's', 'en', 'er', 'es', 'ns', 'ern', 'ens', 'nen'];

    public const int SCORE_EXACT_WORD = 2;
    public const int SCORE_STEM_WORD = 1;

    /** @var string[] The folded words of the query */
    public array $words = [];

    public static function fromQuery(string $query): static
    {
        $driveNameQuery = new static();
        $driveNameQuery->words = array_values(array_unique(static::splitIntoWords(DriveNode::foldName($query))));
        return $driveNameQuery;
    }

    /** @return string[] the words of a folded text: its runs of letters and digits */
    public static function splitIntoWords(string $foldedText): array
    {
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', $foldedText) ?: [] as $word) {
            if ($word !== '') {
                $words[] = $word;
            }
        }
        return $words;
    }

    /** The score of a name that holds every word exactly */
    public function getBestScore(): int
    {
        return count($this->words) * static::SCORE_EXACT_WORD;
    }

    /** @var string A word of a query that names an extension (`*.json`, `*.JSON`): the files ending in it */
    public const string EXTENSION_WORD_PATTERN = '/^\*\.([A-Za-z0-9]{1,10})$/';

    /**
     * The extensions a query names as `*.<extension>` (lower case, without the dot) and the query without those words:
     * `"angebot *.pdf *.docx"` → name query `angebot`, extensions `pdf`, `docx`. A word like `bericht.pdf` stays a name word.
     */
    public static function extractExtensions(string $query): DriveExtensionQuery
    {
        $remainingWords = [];
        $extensions = [];
        foreach (preg_split('/\s+/u', trim($query)) ?: [] as $queryWord) {
            if ($queryWord === '') {
                continue;
            }
            if (preg_match(static::EXTENSION_WORD_PATTERN, $queryWord, $matches) === 1) {
                $extensions[] = strtolower($matches[1]);
                continue;
            }
            $remainingWords[] = $queryWord;
        }
        return DriveExtensionQuery::create(implode(' ', $remainingWords), array_values(array_unique($extensions)));
    }

    /**
     * Whether a file name ends in one of the extensions (none given: every name); compared case-insensitively
     *
     * @param string[] $extensions lower case, without the dot
     */
    public static function hasOneOfExtensions(string $name, array $extensions): bool
    {
        if ($extensions === []) {
            return true;
        }
        $lastDot = strrpos($name, '.');
        if ($lastDot === false || $lastDot === 0) {
            return false;
        }
        return in_array(strtolower(substr($name, $lastDot + 1)), $extensions, true);
    }

    /** Whether one word is long enough to match by stem (else the exact search is all there is) */
    public function hasStemWord(): bool
    {
        return $this->findStemPrefilter() !== null;
    }

    /**
     * The start every stem match of the longest stem word shares, for a database prefilter (`nameFolded LIKE
     * '%<start>%'`); null when no word is long enough. The candidates are then checked with {@see scoreName()}.
     */
    public function findStemPrefilter(): ?string
    {
        $longestWord = '';
        foreach ($this->words as $word) {
            if (strlen($word) >= static::MINIMUM_STEM_LENGTH && strlen($word) > strlen($longestWord)) {
                $longestWord = $word;
            }
        }
        return $longestWord !== '' ? substr($longestWord, 0, static::MINIMUM_STEM_LENGTH) : null;
    }

    /** The match of a name: 0 = no match (a word matches neither exactly nor by stem), else higher = better */
    public function scoreName(string $name): int
    {
        if ($this->words === []) {
            return 0;
        }
        $foldedName = DriveNode::foldName($name);
        $nameWords = static::splitIntoWords($foldedName);
        $score = 0;
        foreach ($this->words as $word) {
            if (str_contains($foldedName, $word)) {
                $score += static::SCORE_EXACT_WORD;
                continue;
            }
            if (!$this->matchesAnyNameWordByStem($word, $nameWords)) {
                return 0;
            }
            $score += static::SCORE_STEM_WORD;
        }
        return $score;
    }

    /** @param string[] $nameWords */
    protected function matchesAnyNameWordByStem(string $word, array $nameWords): bool
    {
        if (strlen($word) < static::MINIMUM_STEM_LENGTH) {
            return false;
        }
        foreach ($nameWords as $nameWord) {
            if (static::matchesByStem($word, $nameWord)) {
                return true;
            }
        }
        return false;
    }

    /** Two folded words that start the same for at least five letters, each then ending, inflecting or going on into a compound part */
    public static function matchesByStem(string $word, string $nameWord): bool
    {
        $commonLength = 0;
        $shorterLength = min(strlen($word), strlen($nameWord));
        while ($commonLength < $shorterLength && $word[$commonLength] === $nameWord[$commonLength]) {
            $commonLength++;
        }
        if ($commonLength < static::MINIMUM_STEM_LENGTH) {
            return false;
        }
        return static::isAllowedRest(substr($word, $commonLength)) && static::isAllowedRest(substr($nameWord, $commonLength));
    }

    protected static function isAllowedRest(string $rest): bool
    {
        return in_array($rest, static::INFLECTION_ENDINGS, true) || strlen($rest) >= static::MINIMUM_COMPOUND_PART_LENGTH;
    }
}
