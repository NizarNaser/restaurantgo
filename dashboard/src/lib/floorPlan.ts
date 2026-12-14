import type { CSSProperties } from 'react';

interface PositionedTable {
  pos_x: number;
  pos_y: number;
  width: number;
  height: number;
}

const EDGE_PADDING = 16;

/**
 * Table positions are absolute pixels laid out on the (wide) desktop
 * editor canvas, so on a narrow screen they can sit past the visible edge.
 * The floor plan therefore lives in a scrollable viewport, with an inner
 * canvas grown to reach the farthest table — never smaller than the
 * viewport itself, so an empty or small hall still fills it.
 */
export function floorCanvasStyle(tables: PositionedTable[]): CSSProperties {
  const right = Math.max(0, ...tables.map((t) => Number(t.pos_x) + Number(t.width)));
  const bottom = Math.max(0, ...tables.map((t) => Number(t.pos_y) + Number(t.height)));
  return {
    position: 'relative',
    width: right + EDGE_PADDING,
    height: bottom + EDGE_PADDING,
    minWidth: '100%',
    minHeight: '100%',
  };
}
