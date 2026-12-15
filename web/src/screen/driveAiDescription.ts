// The picture's AI description of the node answer (`DriveNodeResponse.aiDescription`, drive service 3.17.0) as the
// file drawer of @mgamadeus/ddd-admin-ui shows it (`FileDetailView.aiDescription`, admin-ui 0.25.0: the block
// "Description (AI)" with its AI mark and date). Model output is foreign text: it stays a plain string here and the
// drawer renders it as text, never as HTML or markdown. Pure: no React.
import type { FileDetailView } from '@mgamadeus/ddd-admin-ui/files';
import type { DriveNodeAiDescription } from '../types.ts';

/** The drawer's view of a picture's AI description (the shape of admin-ui's `FileAiDescriptionView`, 0.25.0). */
export interface CloudDriveFileAiDescriptionView {
  /** The description, trimmed; never empty. */
  text: string;
  /** When it was made, as the service answered it; null when unknown. */
  generatedAt: string | null;
  /** The model that wrote it; null when unknown. */
  model: string | null;
  /** The language of `text`; null when unknown. */
  languageCode: string | null;
}

/**
 * The file detail with the AI description (admin-ui 0.25.0 declares `FileDetailView.aiDescription`; an older file
 * manager ignores the field).
 */
export type CloudDriveFileDetailView = FileDetailView & { aiDescription?: CloudDriveFileAiDescriptionView | null };

const optionalTextOf = (value: unknown): string | null => (typeof value === 'string' && value.trim() !== '' ? value.trim() : null);

/** The view of an answer's `aiDescription`: null without one, without text, or for anything that is no object. */
export const driveAiDescriptionViewOf = (aiDescription: DriveNodeAiDescription | null | undefined): CloudDriveFileAiDescriptionView | null => {
  if (aiDescription === null || typeof aiDescription !== 'object') return null;
  const text = optionalTextOf(aiDescription.text);
  if (text === null) return null;
  return {
    text,
    generatedAt: optionalTextOf(aiDescription.generatedAt),
    model: optionalTextOf(aiDescription.model),
    languageCode: optionalTextOf(aiDescription.languageCode),
  };
};
