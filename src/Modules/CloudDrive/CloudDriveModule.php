<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDrive;

use DDD\Infrastructure\Modules\DDDModule;

/**
 * The cloud drive client: the host's side of the drive service `mgamadeus/ddd-clouddrive-server`. The
 * drive's entities are read and written over the service's HTTP API ({@see \DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient},
 * remote repositories of type `REMOTE`), with a call context the host signs per call from its
 * {@see \DDD\Domain\CloudDrive\Services\DriveCallContextProvider}. The host keeps its routes (forwarding traits, file
 * bytes stream through the host), names and labels, the mirror tables of connected drives, the change-feed consumer and
 * the outbox; beside `mgamadeus/ddd-agents` the drive mount and tools of the agent (and, beside the agent's browser as
 * well, the browser's file sink).
 */
class CloudDriveModule extends DDDModule
{
    /**
     * @var string[] The client's namespaces. The server package owns `…\Entities\Server\`,
     *     `…\Repo\DB\Server\`, `…\Services\Server\`, `…\MessageHandlers\` (but `…\MessageHandlers\Anchors\`, the
     *     client's titles of anchored spaces), `DDD\Presentation\Api\Server\CloudDrive\` and
     *     `DDD\Symfony\Commands\CloudDrive\`; no class lies in both packages.
     */
    public const array OWNED_NAMESPACES = [
        'DDD\\Modules\\CloudDrive\\',
        'DDD\\Domain\\CloudDrive\\Entities\\',
        'DDD\\Domain\\CloudDrive\\Exceptions\\',
        'DDD\\Domain\\CloudDrive\\MessageHandlers\\Anchors\\',
        'DDD\\Domain\\CloudDrive\\Repo\\Argus\\Search\\',
        'DDD\\Domain\\CloudDrive\\Repo\\Remote\\',
        'DDD\\Domain\\CloudDrive\\Repo\\DB\\External\\',
        'DDD\\Domain\\CloudDrive\\Repo\\DB\\Feed\\',
        'DDD\\Domain\\CloudDrive\\Repo\\DB\\Outbox\\',
        'DDD\\Domain\\CloudDrive\\Services\\',
        'DDD\\Domain\\CloudDrive\\Testing\\',
        'DDD\\Presentation\\Api\\Admin\\CloudDrive\\',
        'DDD\\Presentation\\Api\\Public\\CloudDrive\\',
        'DDD\\Presentation\\Mcp\\Client\\CloudDrive\\',
        'DDD\\Symfony\\Commands\\CloudDriveClient\\',
    ];

    /** @var string A class of ddd-agents: the agent part of the module registers only beside it */
    public const string AGENTS_PACKAGE_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveStore';

    /** @var string A class of ddd-agents ≥ 0.1.29: the eval isolation registers only beside it */
    public const string AGENTS_EVAL_PARTICIPANT_CLASS = 'DDD\\Domain\\AI\\Services\\Eval\\AgentEvalWorkspaceParticipant';

    /** @var string The save precheck port of ddd-agents ≥ 0.7.9: the drive's precheck registers only beside it */
    public const string AGENTS_SAVE_PRECHECK_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveSavePrecheck';

    /** @var string The file sink port of ddd-agent-browser ≥ 0.2.0: the drive's browser sink registers only beside it */
    public const string BROWSER_FILE_SINK_CLASS = 'DDD\\Domain\\AI\\Services\\Browser\\BrowserFileSink';

    /** @var string A class of AgentConnections (ddd-agents): the external drives register only beside it */
    public const string AGENT_CONNECTIONS_CLASS = 'DDD\\Domain\\AI\\Services\\Connections\\AgentConnectionReach';

    /**
     * @var string The table condition port of ddd-agents (>= 0.5.0, which also has the installation check port): the
     *     drive's installation check and table conditions register only beside it
     */
    public const string FEATURE_TABLE_CONDITION_PROVIDER_CLASS = 'DDD\\Domain\\AI\\Services\\Installation\\AgentFeatureTableConditionProvider';

    /** @var string The record of file changes of ddd-agents: the drive tools' record registers only beside it */
    public const string AGENT_FILE_CHANGES_CLASS = 'DDD\\Domain\\AI\\Services\\Conversations\\FileChanges\\AIConversationFileChangesService';

    /**
     * @var string The conversation files port of ddd-agents (0.46.0): the drive's recorder of downloaded files
     *     and the scan states of a conversation's files register only beside it
     */
    public const string AGENT_CONVERSATION_FILES_CLASS = 'DDD\\Domain\\AI\\Services\\Conversations\\FileChanges\\AgentConversationFilesRecorder';

    /** @var string The file sink port of ddd-agents (files the agent's tools make, e.g. images): the drive's sink registers only beside it */
    public const string AGENT_FILE_SINK_CLASS = 'DDD\\Domain\\AI\\Services\\Files\\AgentFileSink';

    /** @var string The storage facts port of ddd-agents: the drive's places for `describeStorage` register only beside it */
    public const string AGENT_STORAGE_FACTS_PROVIDER_CLASS = 'DDD\\Domain\\AI\\Services\\Storage\\AgentStorageFactsProvider';

    /** @var string The language model ops of mgamadeus/ddd-ai: the search's query translation registers only beside them */
    public const string AI_LANGUAGE_MODEL_ATTRIBUTE_CLASS = 'DDD\\Domain\\AI\\Repo\\Argus\\Attributes\\ArgusLanguageModel';

    /** @var string The image captions of mgamadeus/ddd-ai (4.5.0+): the drive's machine captions of pictures need it */
    public const string AI_IMAGE_CAPTION_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\ImageCaptions\\AIImageCaptionService';

    /** @var string The outbound call counts port of ddd-agents (2.19.0+): the drive's calls by route on each turn's `turnEnd` event */
    public const string AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS = 'DDD\\Domain\\AI\\Services\\Conversations\\OutboundCalls\\AgentOutboundCallCountsProvider';

    /** @var string The process read caches port of ddd-agents (2.19.0+): the drive's read memo is emptied at each step start and fork join */
    public const string AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS = 'DDD\\Domain\\AI\\Services\\Conversations\\OutboundCalls\\AgentProcessReadCachesInvalidator';

    /**
     * @var string The mount search port of ddd-agents (with the side-by-side `findFiles`): the C3 search of a mount of
     *     ours goes out through Argus beside the other places
     */
    public const string AGENT_DRIVE_MOUNT_SEARCH_LOADER_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveMountSearchLoader';

    /** @var string The passage rerank of ddd-ai: the drive search's rerank with a deadline registers only beside it */
    public const string PASSAGE_RERANK_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\Texts\\Rerank\\AIPassageRerankService';

    /** @var string The AI usage envelopes of mgamadeus/ddd-ai: the drive's own envelopes around its model calls need them */
    public const string AI_USAGE_ENVELOPES_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\AIUsageEnvelopesService';

    public static function getOwnedNamespaces(): array
    {
        return self::OWNED_NAMESPACES;
    }

    public static function getSourcePath(): string
    {
        return __DIR__ . '/../..';
    }

    public static function getConfigPath(): ?string
    {
        return __DIR__ . '/../../../config/app';
    }

    public static function getPublicServiceNamespaces(): array
    {
        return [
            'DDD\\Domain\\CloudDrive\\Services\\',
        ];
    }

    public static function getExcludePatterns(): array
    {
        return [...parent::getExcludePatterns(), 'Dtos', 'Modules', 'Testing'];
    }

    /** @var string The grouped mount search port of ddd-agents 2.25.2+ (one request over several mounts) */
    public const string AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveGroupedMountSearchLoader';

    /** @var string The port of ddd-agents 2.26.1+ for a quick answer of a mount search past the deadline */
    public const string AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveTimedOutMountSearchCompleter';

    /** @var string The grouped finder port of ddd-agents 2.26+ (the roots of one connection with one provider search) */
    public const string AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveGroupedFileFinder';

    public static function getNamespacesRequiringClasses(): array
    {
        return [
            // a class below Eval\\ needs both classes: the eval participant of ddd-agents ≥ 0.1.29 and the drive store
            'DDD\\Domain\\CloudDrive\\Services\\AI\\Eval\\' => self::AGENTS_EVAL_PARTICIPANT_CLASS,
            // a class below Browser\\ needs the browser's file sink port and the drive store (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\Browser\\' => self::BROWSER_FILE_SINK_CLASS,
            // a class below SavePrecheck\\ needs the save precheck port of ddd-agents >= 0.7.9
            'DDD\\Domain\\CloudDrive\\Services\\AI\\SavePrecheck\\' => self::AGENTS_SAVE_PRECHECK_CLASS,
            // a class below FileChanges\\ needs the record of file changes of ddd-agents (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\FileChanges\\' => self::AGENT_FILE_CHANGES_CLASS,
            // a class below ConversationFiles\\ needs the conversation files port of ddd-agents (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\ConversationFiles\\' => self::AGENT_CONVERSATION_FILES_CLASS,
            // a class below FileSink\\ needs the file sink port of ddd-agents (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\FileSink\\' => self::AGENT_FILE_SINK_CLASS,
            'DDD\\Domain\\CloudDrive\\Services\\AI\\MountSearches\\' => self::AGENT_DRIVE_MOUNT_SEARCH_LOADER_CLASS,
            // a class below MountSearches\Grouped\ needs the grouped mount search port of ddd-agents 2.25.2+
            'DDD\\Domain\\CloudDrive\\Services\\AI\\MountSearches\\Grouped\\' => self::AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS,
            // a class below MountSearches\TimedOut\ needs the quick answer port of ddd-agents 2.26.1+ (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\MountSearches\\TimedOut\\' => self::AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS,
            // a class below Storage\\ needs the storage facts port of ddd-agents (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\Storage\\' => self::AGENT_STORAGE_FACTS_PROVIDER_CLASS,
            // machine captions of pictures need ddd-ai's image captions (the service and its command)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\Captions\\' => self::AI_IMAGE_CAPTION_SERVICE_CLASS,
            'DDD\\Symfony\\Commands\\CloudDriveClient\\Captions\\' => self::AI_IMAGE_CAPTION_SERVICE_CLASS,
            // a class below CallCounts\\ needs the outbound call counts port of ddd-agents 2.19.0+ (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\CallCounts\\' => self::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS,
            // a class below ReadCaches\\ needs the process read caches port of ddd-agents 2.19.0+
            'DDD\\Domain\\CloudDrive\\Services\\AI\\ReadCaches\\' => self::AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS,
            // external drives (spaces of a drive connection) need AgentConnections of ddd-agents (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\External\\' => self::AGENT_CONNECTIONS_CLASS,
            // a class below External\GroupedFinders\ needs the grouped finder port of ddd-agents 2.26+ (all matching prefixes apply)
            'DDD\\Domain\\CloudDrive\\Services\\AI\\External\\GroupedFinders\\' => self::AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS,
            'DDD\\Domain\\CloudDrive\\Services\\External\\' => self::AGENT_CONNECTIONS_CLASS,
            'DDD\\Domain\\CloudDrive\\Entities\\External\\' => self::AGENT_CONNECTIONS_CLASS,
            'DDD\\Domain\\CloudDrive\\Repo\\DB\\External\\' => self::AGENT_CONNECTIONS_CLASS,
            'DDD\\Domain\\CloudDrive\\Services\\AI\\' => self::AGENTS_PACKAGE_CLASS,
            'DDD\\Domain\\CloudDrive\\Entities\\AI\\' => self::AGENTS_PACKAGE_CLASS,
            'DDD\\Presentation\\Mcp\\Client\\CloudDrive\\' => self::AGENTS_PACKAGE_CLASS,
            // the content search's rerank with a deadline extends ddd-ai's passage rerank
            'DDD\\Domain\\CloudDrive\\Services\\Search\\Rerank\\' => self::PASSAGE_RERANK_SERVICE_CLASS,
            // the drive's own AI usage envelopes around its model calls need ddd-ai's envelopes
            'DDD\\Domain\\CloudDrive\\Services\\Usage\\' => self::AI_USAGE_ENVELOPES_SERVICE_CLASS,
            // the query translation's model call needs ddd-ai's language model ops
            'DDD\\Domain\\CloudDrive\\Services\\Search\\QueryTranslation\\' => self::AI_LANGUAGE_MODEL_ATTRIBUTE_CLASS,
            'DDD\\Domain\\CloudDrive\\Repo\\Argus\\Search\\QueryTranslation\\' => self::AI_LANGUAGE_MODEL_ATTRIBUTE_CLASS,
            // app:agent:check-installation of ddd-agents >= 0.5.0: the rendition check and the drive's table conditions
            'DDD\\Domain\\CloudDrive\\Services\\Installation\\' => self::FEATURE_TABLE_CONDITION_PROVIDER_CLASS,
        ];
    }
}
