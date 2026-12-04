import { BarElement, CategoryScale, Chart as ChartJS, LinearScale, Tooltip } from 'chart.js';
import clsx from 'clsx';
import { useMemo } from 'react';
import { Bar } from 'react-chartjs-2';
import { BAR_STYLE, barOptions, chartColors } from '@/lib/chartTheme';
import { formatDayMonth } from '@/lib/dates';
import { useTheme } from '@/lib/theme';
import type { TrendDay } from '../types';

ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip);

/** "21 Nov", as the rest of the app writes a day (not the browser's "Nov 21"). */
function shortDate(date: string): string {
    return formatDayMonth(date);
}

/** Which colour is which. */
export function TrendLegend() {
    const colors = chartColors(useTheme().theme);

    return (
        <div className="rd-legend">
            <span>
                <span className="rd-swatch" style={{ background: colors.ochre }} />
                Created
            </span>
            <span>
                <span className="rd-swatch" style={{ background: colors.brand }} />
                Done
            </span>
        </div>
    );
}

/** Tasks created vs. done per day, with a table for screen readers; no panel round it. */
export function TrendBars({ trend }: { trend: TrendDay[] }) {
    const colors = chartColors(useTheme().theme);
    const options = useMemo(() => barOptions({ colors, titles: trend.map((day) => day.label) }), [colors, trend]);

    const data = {
        labels: trend.map((day) => shortDate(day.date)),
        datasets: [
            { label: 'Created', data: trend.map((day) => day.created), backgroundColor: colors.ochre, ...BAR_STYLE },
            { label: 'Done', data: trend.map((day) => day.done), backgroundColor: colors.brand, ...BAR_STYLE },
        ],
    };

    return (
        <>
            <div className="rd-chart">
                <Bar
                    data={data}
                    options={options}
                    aria-label="Tasks created and done per day, last 14 days"
                    role="img"
                />
            </div>

            <details className="rd-chart-table">
                <summary>Show as table</summary>
                <table className="rd-table mt-2">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th className="num">Created</th>
                            <th className="num">Done</th>
                        </tr>
                    </thead>
                    <tbody>
                        {trend.map((day) => (
                            <tr key={day.date}>
                                <td>{day.label}</td>
                                <td className="num">{day.created}</td>
                                <td className="num">{day.done}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </details>
        </>
    );
}

interface TrendChartProps {
    trend: TrendDay[];
    createdWeek: number;
    doneWeek: number;
    className?: string;
}

/** The team's tasks created vs. done, as a panel. */
export default function TrendChart({ trend, createdWeek, doneWeek, className }: TrendChartProps) {
    return (
        <section className={clsx('rd-panel', className)} aria-labelledby="trend-title">
            <div className="rd-panel__head">
                <div>
                    <h2 id="trend-title" className="rd-panel__title">
                        Tasks created vs. done
                    </h2>
                    <p className="rd-panel__sub">
                        Last 14 days &middot; {createdWeek} created and {doneWeek} done in the last 7
                    </p>
                </div>
                <TrendLegend />
            </div>
            <TrendBars trend={trend} />
        </section>
    );
}
