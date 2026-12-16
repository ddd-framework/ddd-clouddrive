<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Usage;

/**
 * The AI usage scopes the drive client books under: its model-call scope and the `ENVELOPE.` scopes of the envelopes
 * it opens around its own model calls outside a request or job that has one open (the caption run, the search's query
 * translation and rerank; {@see \DDD\Domain\CloudDrive\Services\Usage\DriveAIUsageEnvelopesService}). A host whose
 * usage scope catalog or AI model call gate knows its scopes lists these constants there ({@see ENVELOPE_SCOPES}).
 * Plain constants: readable without mgamadeus/ddd-ai.
 */
class DriveAIUsageScope
{
    /** Search: the translation of a short content search query into the index languages (the model call itself) */
    public const string CLOUDDRIVE_SEARCH_QUERY_TRANSLATION = 'CLOUDDRIVE.SEARCH.QUERY_TRANSLATION';

    /** Drive: one run of machine captions of pictures (`app:clouddrive:captions:generate`), its vision model calls */
    public const string ENVELOPE_CLOUDDRIVE_CAPTIONS = 'ENVELOPE.CLOUDDRIVE.CAPTIONS';

    /** Search: one query translation (on the screen's search, after the response, or in a command) */
    public const string ENVELOPE_CLOUDDRIVE_SEARCH_QUERY_TRANSLATION = 'ENVELOPE.CLOUDDRIVE.SEARCH.QUERY_TRANSLATION';

    /** Search: the passage rerank of one page of content hits */
    public const string ENVELOPE_CLOUDDRIVE_SEARCH_RERANK = 'ENVELOPE.CLOUDDRIVE.SEARCH.RERANK';

    /** @var string[] Every envelope scope the drive client may open, for a host's scope registry */
    public const array ENVELOPE_SCOPES = [
        self::ENVELOPE_CLOUDDRIVE_CAPTIONS,
        self::ENVELOPE_CLOUDDRIVE_SEARCH_QUERY_TRANSLATION,
        self::ENVELOPE_CLOUDDRIVE_SEARCH_RERANK,
    ];
}
