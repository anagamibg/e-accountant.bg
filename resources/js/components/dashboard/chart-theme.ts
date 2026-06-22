/**
 * Chart colours and shared Recharts settings.
 *
 * Colours come from the CSS theme tokens, so charts follow light and dark
 * mode and the brand colour without being restated per chart.
 */

export const CHART_COLORS = [
    'var(--chart-1)',
    'var(--chart-2)',
    'var(--chart-3)',
    'var(--chart-4)',
    'var(--chart-5)',
    'var(--chart-6)',
    'var(--chart-7)',
    'var(--chart-8)',
];

export const POSITIVE = 'var(--positive)';
export const NEGATIVE = 'var(--negative)';
export const MUTED_AXIS = 'var(--muted-foreground)';
export const GRID = 'var(--border)';

export function colorAt(index: number): string {
    return CHART_COLORS[index % CHART_COLORS.length];
}

export const axisProps = {
    stroke: MUTED_AXIS,
    fontSize: 11,
    tickLine: false,
    axisLine: false,
} as const;

export const gridProps = {
    stroke: GRID,
    strokeDasharray: '3 3',
    vertical: false,
} as const;
