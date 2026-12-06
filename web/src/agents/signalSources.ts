/**
 * The conversation signal sources of the cloud drive that owe the agent no work: a note that a person changed a file
 * (`DRIVE_FILE_CHANGED_BY_PERSON`) is context for the next turn, not a message waiting for an answer. A host registers
 * them with `registerSignalSourcesThatOweNoWork(...CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK)` of
 * `@mgamadeus/ddd-agents/chat` (≥ 0.21.1), or passes them as `furtherSignalSourcesThatOweNoWork` of its agents
 * environment; without it the chat shows such a note as an unanswered message.
 */
export const CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK: readonly string[] = Object.freeze(['DRIVE_FILE_CHANGED_BY_PERSON']);
