import type { BuilderNode } from '../types';
import {
  clampTargetLevel,
  getLevelBounds,
  getSubtreeDepth,
  getSubtreeEnd,
  getSubtreeRange,
} from './tree';

export type NodeMoveCapabilities = {
  canMoveUp: boolean;
  canMoveDown: boolean;
  canMoveLeft: boolean;
  canMoveRight: boolean;
};

export function getPreviousSibling(
  nodes: BuilderNode[],
  nodeId: number,
): BuilderNode | null {
  const index = nodes.findIndex((node) => node.id === nodeId);

  if (index <= 0) {
    return null;
  }

  const node = nodes[index];

  for (let i = index - 1; i >= 0; i -= 1) {
    if (nodes[i].level < node.level) {
      break;
    }

    if (nodes[i].level === node.level && nodes[i].parentId === node.parentId) {
      return nodes[i];
    }
  }

  return null;
}

export function getNextSibling(
  nodes: BuilderNode[],
  nodeId: number,
): BuilderNode | null {
  const index = nodes.findIndex((node) => node.id === nodeId);

  if (index < 0) {
    return null;
  }

  const node = nodes[index];
  const { end } = getSubtreeRange(nodes, nodeId);

  for (let i = end; i < nodes.length; i += 1) {
    if (nodes[i].level < node.level) {
      break;
    }

    if (nodes[i].level === node.level && nodes[i].parentId === node.parentId) {
      return nodes[i];
    }
  }

  return null;
}

export function canIndentNode(
  nodes: BuilderNode[],
  nodeId: number,
  maxLevels: number | null,
): boolean {
  const index = nodes.findIndex((node) => node.id === nodeId);

  if (index <= 0) {
    return false;
  }

  const node = nodes[index];
  const prev = nodes[index - 1];
  const newLevel = prev.level + 1;

  if (maxLevels !== null && newLevel > maxLevels) {
    return false;
  }

  const { start, end } = getSubtreeRange(nodes, nodeId);
  const subtreeDepth = getSubtreeDepth(nodes.slice(start, end), node.level);

  if (maxLevels !== null && newLevel + subtreeDepth > maxLevels) {
    return false;
  }

  return true;
}

export function canOutdentNode(
  nodes: BuilderNode[],
  nodeId: number,
  maxLevels: number | null,
): boolean {
  const index = nodes.findIndex((node) => node.id === nodeId);

  if (index <= 0) {
    return false;
  }

  const node = nodes[index];

  if (node.level <= 1) {
    return false;
  }

  let parentNode: BuilderNode | null = null;

  for (let i = index - 1; i >= 0; i -= 1) {
    if (nodes[i].level === node.level - 1) {
      parentNode = nodes[i];
      break;
    }
  }

  if (!parentNode) {
    return false;
  }

  const { start, end } = getSubtreeRange(nodes, nodeId);

  if (start < 0) {
    return false;
  }

  const subtree = nodes.slice(start, end);
  const rootLevel = subtree[0].level;
  const targetLevel = parentNode.level;
  const parentEnd = getSubtreeRange(nodes, parentNode.id).end;
  let insertIndex = parentEnd;

  if (start < parentEnd) {
    insertIndex -= end - start;
  }

  const remaining = [...nodes.slice(0, start), ...nodes.slice(end)];
  const subtreeDepth = getSubtreeDepth(subtree, rootLevel);
  const bounds = getLevelBounds(remaining, insertIndex, subtreeDepth, maxLevels);

  return clampTargetLevel(targetLevel, bounds) === targetLevel;
}

type MoveIndex = {
  indexById: Map<number, number>;
  nodeById: Map<number, BuilderNode>;
  subtreeEnds: Map<number, number>;
};

// Every builder row reads its move flags on each render, so a selection or collapse click asks
// once per visible row. The helpers above each scan and map the whole menu, which made that
// visible rows × menu nodes. Index a nodes array once and reuse it for every row instead.
// The store replaces `nodes` on every change rather than mutating it, so an index stays valid
// for as long as its array is in use.
const moveIndexes = new WeakMap<BuilderNode[], MoveIndex>();

function getMoveIndex(nodes: BuilderNode[]): MoveIndex {
  let moveIndex = moveIndexes.get(nodes);

  if (!moveIndex) {
    const indexById = new Map<number, number>();
    const nodeById = new Map<number, BuilderNode>();

    nodes.forEach((node, index) => {
      // First index and last node per ID, matching `findIndex()` and `getSubtreeRange()`.
      if (!indexById.has(node.id)) {
        indexById.set(node.id, index);
      }

      nodeById.set(node.id, node);
    });

    moveIndex = { indexById, nodeById, subtreeEnds: new Map() };
    moveIndexes.set(nodes, moveIndex);
  }

  return moveIndex;
}

function getIndexedSubtreeEnd(nodes: BuilderNode[], moveIndex: MoveIndex, start: number): number {
  let end = moveIndex.subtreeEnds.get(start);

  if (end === undefined) {
    end = getSubtreeEnd(nodes, start, moveIndex.nodeById);
    moveIndex.subtreeEnds.set(start, end);
  }

  return end;
}

// The functions below give the same results as `getPreviousSibling()`, `getNextSibling()`,
// `canOutdentNode()` and `canIndentNode()` for the node at `index`, using the shared index.
function hasPreviousSiblingAt(nodes: BuilderNode[], index: number): boolean {
  if (index <= 0) {
    return false;
  }

  const node = nodes[index];

  for (let i = index - 1; i >= 0; i -= 1) {
    if (nodes[i].level < node.level) {
      return false;
    }

    if (nodes[i].level === node.level && nodes[i].parentId === node.parentId) {
      return true;
    }
  }

  return false;
}

function hasNextSiblingAt(nodes: BuilderNode[], moveIndex: MoveIndex, index: number): boolean {
  if (index < 0) {
    return false;
  }

  const node = nodes[index];

  for (let i = getIndexedSubtreeEnd(nodes, moveIndex, index); i < nodes.length; i += 1) {
    if (nodes[i].level < node.level) {
      return false;
    }

    if (nodes[i].level === node.level && nodes[i].parentId === node.parentId) {
      return true;
    }
  }

  return false;
}

function canIndentAt(
  nodes: BuilderNode[],
  moveIndex: MoveIndex,
  index: number,
  maxLevels: number | null,
): boolean {
  if (index <= 0) {
    return false;
  }

  const newLevel = nodes[index - 1].level + 1;

  if (maxLevels === null) {
    return true;
  }

  if (newLevel > maxLevels) {
    return false;
  }

  const end = getIndexedSubtreeEnd(nodes, moveIndex, index);
  const subtreeDepth = getSubtreeDepth(nodes.slice(index, end), nodes[index].level);

  return newLevel + subtreeDepth <= maxLevels;
}

function canOutdentAt(
  nodes: BuilderNode[],
  moveIndex: MoveIndex,
  index: number,
  maxLevels: number | null,
): boolean {
  if (index <= 0) {
    return false;
  }

  const node = nodes[index];

  if (node.level <= 1) {
    return false;
  }

  let parentNode: BuilderNode | null = null;

  for (let i = index - 1; i >= 0; i -= 1) {
    if (nodes[i].level === node.level - 1) {
      parentNode = nodes[i];
      break;
    }
  }

  if (!parentNode) {
    return false;
  }

  const end = getIndexedSubtreeEnd(nodes, moveIndex, index);
  const subtree = nodes.slice(index, end);
  const parentStart = moveIndex.indexById.get(parentNode.id) ?? -1;
  const parentEnd = getIndexedSubtreeEnd(nodes, moveIndex, parentStart);
  const removed = end - index;
  let insertIndex = parentEnd;

  if (index < parentEnd) {
    insertIndex -= removed;
  }

  // `getLevelBounds()` only reads the nodes either side of the insert point in the menu without
  // this subtree, so pass those two rather than copying the whole menu for every row.
  const remainingLength = nodes.length - removed;
  const remainingAt = (i: number) => (i < index ? nodes[i] : nodes[i + removed]);
  const neighbours: BuilderNode[] = [];

  if (insertIndex > 0) {
    neighbours.push(remainingAt(insertIndex - 1));
  }

  const neighbourIndex = neighbours.length;

  if (insertIndex < remainingLength) {
    neighbours.push(remainingAt(insertIndex));
  }

  const subtreeDepth = getSubtreeDepth(subtree, subtree[0].level);
  const bounds = getLevelBounds(neighbours, neighbourIndex, subtreeDepth, maxLevels);

  return clampTargetLevel(parentNode.level, bounds) === parentNode.level;
}

export function getNodeMoveCapabilities(
  nodes: BuilderNode[],
  nodeId: number,
  maxLevels: number | null,
): NodeMoveCapabilities {
  const allowNested = maxLevels === null || maxLevels > 1;
  const moveIndex = getMoveIndex(nodes);
  const index = moveIndex.indexById.get(nodeId) ?? -1;

  return {
    canMoveUp: hasPreviousSiblingAt(nodes, index),
    canMoveDown: hasNextSiblingAt(nodes, moveIndex, index),
    canMoveLeft: allowNested && canOutdentAt(nodes, moveIndex, index, maxLevels),
    canMoveRight: allowNested && canIndentAt(nodes, moveIndex, index, maxLevels),
  };
}
