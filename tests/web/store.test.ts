import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { BuilderActions } from '../../src/web/src/components/BuilderActions';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { useBuilderStore as store } from '../../src/web/src/store';
import { acceptStructureRevision, addNodes } from '../../src/web/src/api';
import {
  buildInitialCollapsedNodeIds,
  saveCollapsedNodeIds,
} from '../../src/web/src/utils/collapsedNodesStorage';
import { baselineMoves } from '../../src/web/src/utils/tree';
import { formatBuilderError } from '../../src/web/src/utils/builderError';
import { computeNodeSelection, type NodeSelectionState } from '../../src/web/src/utils/selection';
import {
  canIndentNode,
  canOutdentNode,
  getNextSibling,
  getNodeMoveCapabilities,
  getPreviousSibling,
} from '../../src/web/src/utils/nodeMoveActions';
import type { BuilderNode, BuilderState } from '../../src/web/src/types';

const nodes = [1, 2, 3].map(id => ({ id, title: `Node ${id}`, level: 1, parentId: null,
  hasDescendants: false, pendingDelete: false })) as BuilderNode[];
const state = () => ({ nodes, stagingEnabled: true, session: { changeCount: 0, hasStructureMoves: false },
  menu: { maxLevels: null }, builderTabs: [] }) as unknown as BuilderState;
const tick = () => new Promise(resolve => setImmediate(resolve));
function reset(send: (method: string, action: string, options: any) => Promise<any>) {
  acceptStructureRevision(1);
  (globalThis as any).window = { Craft: { t: (_: string, s: string) => s,
    cp: { displayNotice() {}, displayError() {} }, sendActionRequest: send } };
  (globalThis as any).confirm = () => true;
  store.setState({ menuId: 1, siteId: 1, nodes, baselineStructureMoves: baselineMoves(nodes),
    structureDirty: false, state: state(), publishing: false, discarding: false });
}
const ids = () => store.getState().nodes.map(n => n.id);

test('repeated Shift-clicks resize from the original selection anchor', () => {
  const visibleNodeIds = [1, 2, 3, 4, 5];
  const shiftClick = (nodeId: number, current: NodeSelectionState) => computeNodeSelection(
    nodeId,
    visibleNodeIds,
    current,
    { shiftKey: true, metaKey: false, ctrlKey: false, toggle: true },
  );
  let selection: NodeSelectionState = {
    selectedNodeIds: [2],
    lastSelectedNodeId: 2,
    selectionAnchorNodeId: 2,
  };

  selection = shiftClick(5, selection);
  assert.deepEqual(selection, {
    selectedNodeIds: [2, 3, 4, 5],
    lastSelectedNodeId: 5,
    selectionAnchorNodeId: 2,
  });

  selection = shiftClick(3, selection);
  assert.deepEqual(selection, {
    selectedNodeIds: [2, 3],
    lastSelectedNodeId: 3,
    selectionAnchorNodeId: 2,
  });

  selection = shiftClick(4, selection);
  assert.deepEqual(selection, {
    selectedNodeIds: [2, 3, 4],
    lastSelectedNodeId: 4,
    selectionAnchorNodeId: 2,
  });
});

test('builder initialization retains safe, copyable server error details', async () => {
  let displayErrorCalls = 0;
  const error = {
    message: 'Request failed',
    response: {
      status: 500,
      statusText: 'Internal Server Error',
      data: {
        name: 'Twig\\Error\\RuntimeError',
        message: 'Variable "siteUrl" does not exist.',
        file: '/app/vendor/twig/Environment.php',
        line: 420,
        trace: [
          { file: '/app/vendor/verbb/navigation/src/elements/Node.php', line: 879, function: 'getUrl' },
        ],
      },
    },
    config: { headers: { Authorization: 'secret-token' } },
  };

  reset(async () => { throw error; });
  (globalThis as any).window.Craft.cp.displayError = () => {
    displayErrorCalls += 1;
  };
  await store.getState().init(1, 1);

  assert.equal(store.getState().error, error);
  assert.equal(displayErrorCalls, 0);
  const details = formatBuilderError(store.getState().error);
  assert.match(details, /HTTP 500 Internal Server Error/);
  assert.match(details, /Variable "siteUrl" does not exist/);
  assert.match(details, /Node\.php:879 — getUrl/);
  assert.doesNotMatch(details, /secret-token/);
});

test('a fully expanded large tree remains expanded after reload', () => {
  let storedValue: unknown;

  (globalThis as any).window = {
    Craft: {
      getLocalStorage: (_key: string, defaultValue: unknown) => storedValue ?? defaultValue,
      setLocalStorage: (_key: string, value: unknown) => {
        storedValue = value;
      },
    },
  };

  const largeTree = Array.from({ length: 101 }, (_, index) => ({
    id: index + 1,
    hasDescendants: index === 0,
  }));

  assert.deepEqual(buildInitialCollapsedNodeIds(largeTree, 1, 1), { 1: true });

  saveCollapsedNodeIds(1, 1, {});

  assert.deepEqual(buildInitialCollapsedNodeIds(largeTree, 1, 1), {});
});

test('a drag during delete survives the response and remains dirty', async () => {
  let complete!: (response: any) => void;
  reset(() => new Promise(resolve => { complete = resolve; }));
  const request = store.getState().deleteNode(3);
  store.getState().setNodes([nodes[1], nodes[0], nodes[2]]);
  complete({ data: { nodes: [nodes[0], nodes[1], { ...nodes[2], pendingDelete: true }], session: { changeCount: 1 } } });
  await request;
  assert.deepEqual(ids(), [2, 1, 3]);
  assert.equal(store.getState().structureDirty, true);
  assert.equal(store.getState().state?.session?.changeCount, 1);
});

test('old menu responses cannot overwrite the current menu', async () => {
  let complete!: (response: any) => void;
  reset(() => new Promise(resolve => { complete = resolve; }));
  const request = store.getState().deleteNode(3);
  store.setState({ menuId: 99, siteId: 2, nodes: [{ ...nodes[0], id: 99 }] });
  complete({ data: { nodes, session: { changeCount: 1 } } });
  await request;
  assert.deepEqual(ids(), [99]);
});

test('mutations for one menu reach the server in invocation order', async () => {
  const calls: Array<{ id: number; complete: (response: any) => void }> = [];
  reset((_method, _action, options) => new Promise(complete => calls.push({ id: options.data.nodeId, complete })));
  const first = store.getState().deleteNode(1);
  const second = store.getState().deleteNode(2);
  assert.deepEqual(calls.map(c => c.id), [1]);
  calls[0].complete({ data: { nodes: nodes.slice(1), session: null } });
  await tick();
  assert.deepEqual(calls.map(c => c.id), [1, 2]);
  calls[1].complete({ data: { nodes: nodes.slice(2), session: null } });
  await Promise.all([first, second]);
  assert.deepEqual(ids(), [3]);
  assert.equal(store.getState().state?.session, null);
});

test('discard resets structure when no newer edit was made', async () => {
  reset(async (_method, action) => ({ data: action.endsWith('get-state') ? state() : {} }));
  store.getState().setNodes([nodes[1], nodes[0], nodes[2]]);
  await store.getState().discard();
  assert.deepEqual(ids(), [1, 2, 3]);
  assert.equal(store.getState().structureDirty, false);
});

test('publish refresh preserves a drag made after the save started', async () => {
  let complete!: (response: any) => void;
  reset(async (_method, action) => action.endsWith('get-state')
    ? { data: state() } : new Promise(resolve => { complete = resolve; }));
  const request = store.getState().publish();
  store.getState().setNodes([nodes[2], nodes[0], nodes[1]]);
  complete({ data: {} });
  await request;
  assert.deepEqual(ids(), [3, 1, 2]);
  assert.equal(store.getState().structureDirty, true);
});

test('refresh reconciles against edits made while it was loading', async () => {
  let complete!: (response: any) => void;
  reset(() => new Promise(resolve => { complete = resolve; }));
  const request = store.getState().refresh();
  store.getState().setNodes([nodes[1], nodes[0], nodes[2]]);
  complete({ data: state() });
  await request;
  assert.deepEqual(ids(), [2, 1, 3]);
  assert.equal(store.getState().structureDirty, true);
});

test('returning to the old baseline during publish remains a new unsaved edit', async () => {
  let complete!: (response: any) => void;
  const savedOrder = [nodes[1], nodes[0], nodes[2]];
  reset(async (_method, action) => action.endsWith('get-state')
    ? { data: { ...state(), nodes: savedOrder } } : new Promise(resolve => { complete = resolve; }));
  store.getState().setNodes(savedOrder);
  const request = store.getState().publish();
  store.getState().setNodes(nodes);
  assert.equal(store.getState().structureDirty, false);
  complete({ data: {} });
  await request;
  assert.deepEqual(ids(), [1, 2, 3]);
  assert.equal(store.getState().structureDirty, true);
});

test('queued live structure writes carry forward the preceding successful revision', async () => {
  const api = await import('../../src/web/src/api');
  const sent: string[] = [];
  let complete!: (value: any) => void;
  reset(async (_method, action, options) => {
    if (action.endsWith('get-state')) return { data: { ...state(), structureRevision: 'baseline' } };
    sent.push(options.data.structureRevision);
    if (sent.length === 1) return new Promise(resolve => { complete = resolve; });
    return { data: { structureRevision: 'second' } };
  });
  const loaded = await api.fetchBuilderState(1, 1);
  api.acceptStructureRevision(1, loaded.structureRevision);
  const first = api.applyStructure(1, 1, [], 'baseline');
  const second = api.applyStructure(1, 1, [], 'baseline');
  complete({ data: { structureRevision: 'first' } });
  await Promise.all([first, second]);
  assert.deepEqual(sent, ['baseline', 'first']);
});


test('publishing after duplication uses the returned structure baseline', async () => {
  const api = await import('../../src/web/src/api');
  let sent: string | undefined;
  reset(async (_method, action, options) => {
    if (action.endsWith('get-state')) return { data: { ...state(), structureRevision: 'before-duplicate' } };
    if (action.endsWith('duplicate-nodes')) return { data: { previousStructureRevision: 'before-duplicate', structureRevision: 'after-duplicate' } };
    sent = options.data.structureRevision;
    return { data: {} };
  });
  const loaded = await api.fetchBuilderState(1, 1);
  api.acceptStructureRevision(1, loaded.structureRevision);
  await api.duplicateNodes(1, 1, [1]);
  await api.publishMenu(1, 1, true, [], 'before-duplicate');
  assert.equal(sent, 'after-duplicate');
});


for (const mutation of ['status', 'refresh', 'duplicate'] as const) {
  test(`a ${mutation} response cannot bless a dirty tree after another editor saves`, async () => {
    let revision = 'original';
    let serverNodes = nodes;
    let sent: any;
    reset(async (_method, action, options) => {
      if (action.endsWith('get-state')) return { data: { ...state(), nodes: serverNodes, structureRevision: revision } };
      if (action.endsWith('publish')) { sent = { ...options.data }; return { data: {} }; }
      return { data: { nodes: serverNodes, session: null, previousStructureRevision: revision, structureRevision: revision } };
    });
    await store.getState().init(1, 1);
    store.getState().setNodes([nodes[1], nodes[0], nodes[2]]);
    revision = 'other-editor';
    serverNodes = [nodes[2], nodes[0], nodes[1]];
    if (mutation === 'refresh') await store.getState().refresh();
    else if (mutation === 'duplicate') await store.getState().duplicateNode(1);
    else {
      store.getState().setSelectedNodeIds([1]);
      await store.getState().setSelectedNodesStatus('disabled');
    }
    await store.getState().publish();
    assert.equal(sent.structureRevision, 'original');
    assert.deepEqual(sent.moves.map((move: any) => move.elementId), [2, 1, 3]);
  });
}

test('reopening a saved draft retains the revision its ordering was based on', async () => {
  let sent: any;
  reset(async (_method, action, options) => {
    if (action.endsWith('get-state')) return { data: { ...state(), nodes: [nodes[2], nodes[0], nodes[1]],
      structureRevision: 'other-editor', session: { ...state().session, hasStructureMoves: true,
        structureRevision: 'draft-baseline', structureMoves: baselineMoves([nodes[1], nodes[0], nodes[2]]) } } };
    sent = { ...options.data };
    return { data: {} };
  });
  await store.getState().init(1, 1);
  await store.getState().publish();
  assert.equal(sent.structureRevision, 'draft-baseline');
});

test('reopening a rejected structure draft restores its new parent and children', async () => {
  const restoredMoves = [
    { elementId: 1, parentId: null, prevId: null },
    { elementId: 2, parentId: 1, prevId: null },
    { elementId: 3, parentId: null, prevId: 1 },
  ];

  reset(async (_method, action) => ({
    data: action.endsWith('get-state')
      ? {
          ...state(),
          session: {
            ...state().session,
            changeCount: 1,
            hasStructureMoves: true,
            structureRevision: 'draft-baseline',
            structureMoves: restoredMoves,
          },
        }
      : {},
  }));

  await store.getState().init(1, 1);

  assert.deepEqual(ids(), [1, 2, 3]);
  assert.equal(store.getState().nodes[0].hasDescendants, true);
  assert.equal(store.getState().nodes[1].parentId, 1);
  assert.equal(store.getState().nodes[1].level, 2);
  assert.equal(store.getState().structureDirty, true);
});

test('an older draft with no known baseline cannot adopt the current revision', async () => {
  let sent: any;
  reset(async (_method, action, options) => {
    if (action.endsWith('get-state')) return { data: { ...state(), structureRevision: 'current',
      session: { ...state().session, hasStructureMoves: true, structureMoves: baselineMoves([nodes[1], nodes[0], nodes[2]]) } } };
    sent = { ...options.data };
    return { data: {} };
  });
  await store.getState().init(1, 1);
  await store.getState().publish();
  assert.equal(sent.structureRevision, '');
});

test('saving a draft sends the baseline retained across an unrelated server change', async () => {
  let revision = 'original';
  let sent: any;
  reset(async (_method, action, options) => {
    if (action.endsWith('get-state')) return { data: { ...state(), structureRevision: revision } };
    sent = { ...options.data };
    return { data: {} };
  });
  await store.getState().init(1, 1);
  store.getState().setNodes([nodes[1], nodes[0], nodes[2]]);
  revision = 'other-editor';
  await store.getState().refresh();
  await store.getState().saveDraft();
  assert.equal(sent.structureRevision, 'original');
});

test('rejected publication preserves edits and permits a successful retry', async () => {
  let fail = true;
  const saved = [nodes[2], nodes[0], nodes[1]];
  reset(async (_method, action) => {
    if (action.endsWith('get-state')) return { data: { ...state(), nodes: saved } };
    if (fail) throw new Error('Rejected save');
    return { data: {} };
  });
  const baseline = store.getState().baselineStructureMoves;
  store.getState().setNodes(saved);
  await store.getState().publish();
  assert.deepEqual(store.getState().nodes, saved);
  assert.deepEqual(store.getState().baselineStructureMoves, baseline);
  assert.equal(store.getState().structureDirty, true);
  assert.equal(store.getState().publishing, false);
  assert.equal(store.getState().saveFeedbackState, 'error');
  fail = false;
  await store.getState().publish();
  assert.deepEqual(ids(), [3, 1, 2]);
  assert.equal(store.getState().structureDirty, false);
  assert.equal(store.getState().publishing, false);
});

test('a rejected live reorder restores the persisted tree and revision', async () => {
  reset(async (_method, action) => {
    if (action.endsWith('get-state')) return { data: { ...state(), stagingEnabled: false, structureRevision: 'persisted' } };
    throw new Error('Rejected live reorder');
  });
  const changed = [nodes[1], nodes[0], nodes[2]];
  store.setState({ nodes: changed, structureDirty: true, state: { ...state(), stagingEnabled: false } });
  await store.getState().persistLiveStructure(baselineMoves(changed));
  assert.deepEqual(ids(), [1, 2, 3]);
  assert.equal(store.getState().structureDirty, false);
  assert.equal(store.getState().state?.structureRevision, 'persisted');
});

test('returning to the baseline while a live save is pending persists the return move', async () => {
  const calls: Array<{ order: number[]; complete: (response: any) => void }> = [];
  reset((_method, _action, options) => new Promise(complete => calls.push({ order: options.data.moves.map((m: any) => m.elementId), complete })));
  store.setState({ state: { ...state(), stagingEnabled: false } });
  store.getState().setNodes([nodes[1], nodes[0], nodes[2]]);
  store.getState().setNodes(nodes);
  calls[0].complete({ data: { structureRevision: 'first' } });
  await tick();
  assert.equal(calls.length, 2);
  assert.deepEqual(calls[1].order, [1, 2, 3]);
  calls[1].complete({ data: { structureRevision: 'second' } });
  await tick();
  assert.deepEqual(ids(), [1, 2, 3]);
  assert.deepEqual(store.getState().baselineStructureMoves, baselineMoves(nodes));
  assert.equal(store.getState().structureDirty, false);
});

test('a newer live move survives recovery from an earlier rejected move', async () => {
  let finishRefresh!: (response: any) => void;
  let finishSave!: (response: any) => void;
  let writes = 0;
  reset(async (_method, action) => {
    if (action.endsWith('get-state')) return new Promise(resolve => { finishRefresh = resolve; });
    if (++writes === 1) throw new Error('Rejected first move');
    return new Promise(resolve => { finishSave = resolve; });
  });
  store.setState({ state: { ...state(), stagingEnabled: false } });
  store.getState().setNodes([nodes[1], nodes[0], nodes[2]]);
  await tick();
  store.getState().setNodes([nodes[2], nodes[1], nodes[0]]);
  finishRefresh({ data: { ...state(), stagingEnabled: false } });
  await tick();
  assert.deepEqual(ids(), [3, 2, 1]);
  assert.equal(store.getState().structureDirty, true);
  finishSave({ data: { structureRevision: 'newest' } });
  await tick();
  assert.deepEqual(ids(), [3, 2, 1]);
  assert.equal(store.getState().structureDirty, false);
});


test('menu content remains available with live structure saves while staging controls stay hidden', () => {
  const initial = store.getInitialState();
  const snapshot = { ...initial };
  try {
    for (const stagingEnabled of [true, false]) {
      Object.assign(initial, { loading: false, error: null, structureDirty: true,
        state: { ...state(), stagingEnabled, settingsUrl: '/settings',
          permissions: { canEditSettings: false }, menuContent: { hasFields: true } } });
      const html = renderToStaticMarkup(React.createElement(BuilderActions, {
        initialSettingsUrl: '/settings', initialCanEditSettings: false,
      }));
      assert.ok(html.includes('Menu content'));
      assert.equal(html.includes('Discard'), stagingEnabled);
      assert.equal(html.includes('>Save<'), stagingEnabled);
    }
  } finally {
    Object.assign(initial, snapshot);
  }
});


test('a lost add response reuses its request identity, while a new add gets a new identity', async () => {
  const requests: any[] = [];
  reset(async (_method, action, options) => {
    assert.equal(action, 'navigation/nodes/add-nodes');
    requests.push(options.data);
    if (requests.length === 1) throw new Error('Response lost after server commit');
    return { data: { changeCount: 1 } };
  });
  const payload = [{ menuId: 902, siteId: 1, title: 'Retry me', url: '/retry' }];
  await assert.rejects(addNodes(payload));
  await addNodes(payload);
  await addNodes(payload);
  assert.match(requests[0].requestId, /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/);
  assert.equal(requests[1].requestId, requests[0].requestId);
  assert.notEqual(requests[2].requestId, requests[1].requestId);
});

test('duplicate retries retain the old revision after a lost response and adopt it only after reload', async () => {
  const { duplicateNodes } = await import('../../src/web/src/api');
  const sent: string[] = [];
  let current = 'before';
  let drop = true;
  reset(async (_method, action, options) => {
    if (action.endsWith('get-state')) return { data: { ...state(), structureRevision: current } };
    assert.equal(action, 'navigation/builder/duplicate-nodes');
    const expected = options.data.structureRevision;
    sent.push(expected);
    if (expected !== current) throw { response: { status: 409 } };
    const previous = current;
    current = `${current}-copy`;
    if (drop) { drop = false; throw new Error('Response lost after duplication'); }
    return { data: { previousStructureRevision: previous, structureRevision: current } };
  });
  await store.getState().init(1, 1);
  await assert.rejects(duplicateNodes(1, 1, [1]));
  await assert.rejects(duplicateNodes(1, 1, [1]));
  assert.deepEqual(sent, ['before', 'before']);
  await store.getState().init(1, 1);
  await duplicateNodes(1, 1, [1]);
  await duplicateNodes(1, 1, [1]);
  assert.deepEqual(sent, ['before', 'before', 'before-copy', 'before-copy-copy']);
});

test('cross-site copy retries keep the last acknowledged revision', async () => {
  const { copyNodesToSite } = await import('../../src/web/src/api');
  const sent: string[] = [];
  let current = 'source-tree';
  let drop = true;
  reset(async (_method, action, options) => {
    if (action.endsWith('get-state')) return { data: { ...state(), structureRevision: current } };
    assert.equal(action, 'navigation/nodes/copy-to-site');
    const revision = options.data.structureRevision;
    sent.push(revision);
    if (revision !== current) throw { response: { status: 409 } };
    const previous = current;
    current += '-copy';
    if (drop) { drop = false; throw new Error('Response lost after copy'); }
    return { data: { previousStructureRevision: previous, structureRevision: current } };
  });
  await store.getState().init(1, 1);
  await assert.rejects(copyNodesToSite(1, 1, [1], 2));
  await assert.rejects(copyNodesToSite(1, 1, [1], 2));
  assert.deepEqual(sent, ['source-tree', 'source-tree']);
  await store.getState().init(1, 1);
  await copyNodesToSite(1, 1, [1], 2);
  await copyNodesToSite(1, 1, [1], 2);
  assert.deepEqual(sent, ['source-tree', 'source-tree', 'source-tree-copy', 'source-tree-copy-copy']);
});

test('copy dialog receives a failure result and can retry without losing its options', async () => {
  let fail = true;
  reset(async (_method, action) => {
    if (action.endsWith('get-state')) return { data: state() };
    if (fail) { fail = false; throw new Error('Connection interrupted'); }
    return { data: { copiedNodeIds: [4] } };
  });
  assert.equal(await store.getState().copyNodesToSite([1], 2, true, true), false);
  assert.equal(await store.getState().copyNodesToSite([1], 2, true, true), true);
});

test('row move flags match the sibling, indent and outdent helpers for every node and depth limit', () => {
  let seed = 7;
  const random = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
  const tree: BuilderNode[] = [];
  const ancestors: BuilderNode[] = [];
  for (let id = 1; id <= 400; id++) {
    const previousLevel = tree.length ? tree[tree.length - 1].level : 0;
    const level = Math.min(6, 1 + Math.floor(random() * (previousLevel + 1)));
    ancestors.length = level - 1;
    const node = { id, title: `Node ${id}`, level, parentId: ancestors[level - 2]?.id ?? null,
      hasDescendants: false, pendingDelete: false } as BuilderNode;
    ancestors.push(node);
    tree.push(node);
  }
  // Levels that disagree with parent IDs reach the subtree helper's descendant check.
  const inconsistent = tree.map((node, i) => {
    if (i % 37 === 5 && node.level > 2) return { ...node, level: node.level - 1 };
    return i % 41 === 7 && node.level > 3 ? { ...node, level: node.level - 2 } : node;
  });
  // A different array of the same nodes must not reuse another array's index.
  const rotated = [...tree.slice(150), ...tree.slice(0, 150)];
  const expected = (list: BuilderNode[], nodeId: number, maxLevels: number | null) => {
    const allowNested = maxLevels === null || maxLevels > 1;
    return {
      canMoveUp: getPreviousSibling(list, nodeId) !== null,
      canMoveDown: getNextSibling(list, nodeId) !== null,
      canMoveLeft: allowNested && canOutdentNode(list, nodeId, maxLevels),
      canMoveRight: allowNested && canIndentNode(list, nodeId, maxLevels),
    };
  };
  const seen = new Set<string>();
  for (const list of [tree, inconsistent, rotated]) {
    for (const maxLevels of [null, 1, 2, 3, 4, 5, 6]) {
      for (const nodeId of [...list.map(node => node.id), 999]) {
        const flags = getNodeMoveCapabilities(list, nodeId, maxLevels);
        assert.deepEqual(flags, expected(list, nodeId, maxLevels), `node ${nodeId}, maxLevels ${maxLevels}`);
        for (const [flag, value] of Object.entries(flags)) seen.add(`${flag}:${value}`);
      }
    }
  }
  assert.equal(seen.size, 8, 'Every flag must be both true and false somewhere in the sweep');
});
