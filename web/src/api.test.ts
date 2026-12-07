import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { configureStore } from '@reduxjs/toolkit';
import { createApi } from '@reduxjs/toolkit/query/react';
import { type CloudDriveApi, createCloudDriveApi, scopedCloudDriveArgOf } from './api.ts';

interface RecordedRequest {
  url: string;
  method?: string;
  body?: unknown;
}

/** A host api on RTK Query whose base query records every request and answers an empty page. */
const setupStore = () => {
  const requests: RecordedRequest[] = [];
  const baseApi = createApi({
    reducerPath: 'api',
    baseQuery: async (request: RecordedRequest) => {
      requests.push(request);
      return { data: { nodes: { elements: [] } } };
    },
    endpoints: () => ({}),
  });
  const store = configureStore({
    reducer: { [baseApi.reducerPath]: baseApi.reducer },
    middleware: getDefault => getDefault().concat(baseApi.middleware),
  });
  return { baseApi, store, requests };
};

interface RecordedHookCall {
  endpointName: string;
  arg: unknown;
  options?: unknown;
  request: RecordedRequest;
}

/**
 * A stand-in for the host's api that hands out recording hooks: a query hook records its argument and the request its
 * definition builds; a mutation hook answers one stable trigger per endpoint that does the same.
 */
const setupRecordingApi = () => {
  const calls: RecordedHookCall[] = [];
  type Definition = { kind: 'query' | 'mutation'; query: (arg: unknown) => RecordedRequest };
  const recordingApi = {
    reducerPath: 'recording',
    enhanceEndpoints: () => recordingApi,
    injectEndpoints: ({ endpoints }: { endpoints: (build: unknown) => Record<string, Definition> }) => {
      const definitions = endpoints({
        query: (definition: { query: Definition['query'] }) => ({ kind: 'query', ...definition }),
        mutation: (definition: { query: Definition['query'] }) => ({ kind: 'mutation', ...definition }),
      });
      const hooks: Record<string, unknown> = {};
      for (const [endpointName, definition] of Object.entries(definitions)) {
        const hookName = `use${endpointName.charAt(0).toUpperCase()}${endpointName.slice(1)}${definition.kind === 'query' ? 'Query' : 'Mutation'}`;
        if (definition.kind === 'query') {
          hooks[hookName] = (arg: unknown, options?: unknown) => {
            calls.push({ endpointName, arg, options, request: definition.query(arg) });
            return { isLoading: true };
          };
        } else {
          const trigger = (arg: unknown) => {
            calls.push({ endpointName, arg, request: definition.query(arg) });
            return { unwrap: async () => ({}), abort: () => undefined };
          };
          const state = { isLoading: false };
          hooks[hookName] = () => [trigger, state];
        }
      }
      return hooks;
    },
  };
  return { recordingApi, calls };
};

const locationPrefixOf = ({ locationId }: { locationId: number }): string => `/api/cloudDrive/locations/${locationId}`;

describe('createCloudDriveApi with a fixed prefix', () => {
  it('requests on the prefix and answers the same hooks for the same prefix', async () => {
    const { baseApi, store, requests } = setupStore();
    const api = createCloudDriveApi({ baseApi, apiPrefix: '/api/drive/' });
    assert.equal(createCloudDriveApi({ baseApi, apiPrefix: '/api/drive' }).useDriveChildrenQuery, api.useDriveChildrenQuery);
    assert.equal(api.audience, undefined);
    assert.equal(api.hasExternalDrives, undefined);
    const endpoints = (baseApi as unknown as { endpoints: Record<string, { initiate: (arg: unknown) => never }> }).endpoints;
    await store.dispatch(endpoints.adminUiDriveChildren!.initiate({ driveSpaceId: 3 }));
    assert.deepEqual(requests.map(request => request.url), ['/api/drive/spaces/3/children?includeSystem=false']);
  });
});

describe('createCloudDriveApi with a prefix resolver', () => {
  it('serves every scope through one injection, each on its own prefix and cache entry', async () => {
    const { baseApi, store, requests } = setupStore();
    createCloudDriveApi({ baseApi, apiPrefixOf: locationPrefixOf });
    // a second scoped api on the same host api reuses the injection (RTK would warn on a second one)
    createCloudDriveApi({ baseApi, apiPrefixOf: locationPrefixOf, audience: 'shared' });
    const endpoints = (baseApi as unknown as { endpoints: Record<string, { initiate: (arg: unknown) => never }> }).endpoints;
    const children = endpoints.adminUiDriveChildrenScoped!;
    const prefixesOf = (locationId: number) => ({
      apiPrefix: `/api/cloudDrive/locations/${locationId}`,
      externalApiPrefix: `/api/cloudDrive/locations/${locationId}/external`,
    });

    await store.dispatch(children.initiate(scopedCloudDriveArgOf(prefixesOf(1), { driveSpaceId: 3 })));
    await store.dispatch(children.initiate(scopedCloudDriveArgOf(prefixesOf(2), { driveSpaceId: 3 })));
    await store.dispatch(children.initiate(scopedCloudDriveArgOf(prefixesOf(1), { driveSpaceId: 3 })));

    assert.deepEqual(requests.map(request => request.url), [
      '/api/cloudDrive/locations/1/spaces/3/children?includeSystem=false',
      '/api/cloudDrive/locations/2/spaces/3/children?includeSystem=false',
    ]);
    const cacheKeys = Object.keys((store.getState() as { api: { queries: Record<string, unknown> } }).api.queries);
    assert.equal(cacheKeys.length, 2);
    assert.ok(cacheKeys.some(key => key.includes('/api/cloudDrive/locations/1')));
    assert.ok(cacheKeys.some(key => key.includes('/api/cloudDrive/locations/2')));
  });

  it('lives beside a fixed-prefix api on the same host api', () => {
    const { baseApi } = setupStore();
    createCloudDriveApi({ baseApi, apiPrefix: '/api/drive' });
    createCloudDriveApi({ baseApi, apiPrefixOf: locationPrefixOf });
    const endpointNames = Object.keys((baseApi as unknown as { endpoints: Record<string, unknown> }).endpoints);
    assert.ok(endpointNames.includes('adminUiDriveChildren'));
    assert.ok(endpointNames.includes('adminUiDriveChildrenScoped'));
  });

  it('hands the resolved prefix to every query hook of a scope and keeps the hook options', () => {
    const { recordingApi, calls } = setupRecordingApi();
    const scopedApi = createCloudDriveApi({ baseApi: recordingApi, apiPrefixOf: locationPrefixOf });
    const firstLocation: CloudDriveApi = scopedApi.forScope({ locationId: 1 });
    const secondLocation = scopedApi.forScope({ locationId: 2 });

    firstLocation.useDriveChildrenQuery({ driveSpaceId: 3, folderNodeId: 8 }, { skip: false });
    secondLocation.useDriveSpacesQuery();
    secondLocation.useExternalDriveSpacesQuery();

    assert.deepEqual(calls.map(call => call.request.url), [
      '/api/cloudDrive/locations/1/spaces/3/children?folderNodeId=8&includeSystem=false',
      '/api/cloudDrive/locations/2/spaces/list',
      '/api/cloudDrive/locations/2/external/spaces/list',
    ]);
    assert.deepEqual(calls[0]?.arg, {
      cloudDriveScope: { apiPrefix: '/api/cloudDrive/locations/1', externalApiPrefix: '/api/cloudDrive/locations/1/external' },
      arg: { driveSpaceId: 3, folderNodeId: 8 },
    });
    assert.deepEqual(calls[0]?.options, { skip: false });
    assert.equal(calls[0]?.endpointName, 'adminUiDriveChildrenScoped');
  });

  it('wraps mutation triggers once, so a scope answers stable triggers', async () => {
    const { recordingApi, calls } = setupRecordingApi();
    const location = createCloudDriveApi({ baseApi: recordingApi, apiPrefixOf: locationPrefixOf }).forScope({ locationId: 5 });
    const [firstTrigger, state] = location.useTrashDriveNodeMutation();
    const [secondTrigger] = location.useTrashDriveNodeMutation();
    assert.equal(firstTrigger, secondTrigger);
    assert.deepEqual(state, { isLoading: false });

    await firstTrigger({ driveNodeId: 40 }).unwrap();
    assert.deepEqual(calls.at(-1)?.request, { url: '/api/cloudDrive/locations/5/nodes/40/trash', method: 'POST' });
  });

  it('answers the same api for the same resolved prefix, and the flags of the options', () => {
    const { recordingApi, calls } = setupRecordingApi();
    const scopedApi = createCloudDriveApi({
      baseApi: recordingApi,
      apiPrefixOf: (locationId: number) => `/api/cloudDrive/locations/${locationId}/`,
      externalApiPrefixOf: locationId => `/api/connected/${locationId}`,
      audience: 'shared',
    });
    const location = scopedApi.forScope(4);
    assert.equal(scopedApi.forScope(4), location);
    assert.notEqual(scopedApi.forScope(6), location);
    assert.equal(location.audience, 'shared');
    assert.equal(location.hasExternalDrives, true);

    location.useExternalDriveSpacesQuery();
    location.useDriveSpacesQuery();
    assert.deepEqual(calls.map(call => call.request.url), ['/api/connected/4/spaces/list', '/api/cloudDrive/locations/4/spaces/list']);
  });

  it('reports no connected drives without an external resolver', () => {
    const { recordingApi } = setupRecordingApi();
    const location = createCloudDriveApi({ baseApi: recordingApi, apiPrefixOf: locationPrefixOf }).forScope({ locationId: 1 });
    assert.equal(location.hasExternalDrives, undefined);
    assert.equal(location.audience, undefined);
  });
});
