// `@mgamadeus/ddd-clouddrive/pure`: the cloud drive without React, RTK or `@mgamadeus/ddd-admin-ui`. The request
// builders of every route (`buildCloudDriveRequests`: path with query string, method, body), the upload sender
// (`sendDriveUpload`: the bytes of a reservation in one request or in parts, with retries) with its idempotency key,
// the size and time helpers and the payload types. For a host that sends the requests itself: a worker, server code, a
// test, its own client. `.` exports the request builders too, beside the RTK Query injection; `./screen` the upload
// sender, beside the screen.
export { buildCloudDriveRequests, defaultExternalApiPrefixOf } from '../requests.ts';
export type { CloudDriveRequest, CloudDriveRequests } from '../requests.ts';
export {
  DRIVE_UPLOAD_ATTEMPTS,
  DRIVE_UPLOAD_BODY_TYPE,
  driveUploadIdempotencyKeyOf,
  formatDriveSize,
  parseDriveTime,
  sendDriveUpload,
} from '../screen/upload.ts';
export type { DriveUploadIdentity, DriveUploadProgress, DriveUploadSender } from '../screen/upload.ts';
export type * from '../types.ts';
