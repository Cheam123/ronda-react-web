import { router } from '@inertiajs/react';
import {
    CategoryScale,
    Chart as ChartJS,
    type ChartOptions,
    Filler,
    LinearScale,
    LineElement,
    PointElement,
    Tooltip,
} from 'chart.js';
import clsx from 'clsx';
import { useMemo, useState } from 'react';
import { Line } from 'react-chartjs-2';
import PageHeader from '@/Components/surface/PageHeader';
import SurfacePage from '@/Components/surface/SurfacePage';
import AppLayout from '@/Layouts/AppLayout';
import { chartColors } from '@/lib/chartTheme';
import { compactNumber, formatNumber, pluralize } from '@/lib/format';
import { useTheme } from '@/lib/theme';
import KpiTile from '@/Pages/Dashboard/Partials/KpiTile';

ChartJS.register(CategoryScale, LinearScale, LineElement, PointElement, Filler, Tooltip);

type AlarmState = 'ok' | 'alarm' | 'no_data';
type MetricUnit = 'percent' | 'bytes' | 'seconds' | 'count';

interface Alarm {
    name: string;
    label: string;
    state: AlarmState;
    state_label: string;
    condition: string | null;
    since: string | null;
    since_label: string | null;
}

interface Metric {
    key: string;
    label: string;
    icon: string;
    unit: MetricUnit;
    /**
     * latest: the newest reading (a gauge); total: everything added up (a
     * count of events); uptime: the share of the uptime checks that passed.
     */
    summary: 'latest' | 'total' | 'uptime';
    /** hours: the last three, in five-minute steps; today: since midnight, by the hour. */
    window: 'hours' | 'today';
    set_up: boolean;
    connected: boolean;
    value: number | null;
    points: (number | null)[];
    labels: string[];
    /** Claude tokens: [in, out]. */
    parts: number[] | null;
    in_alarm: boolean;
}

interface FailedJob {
    id: number;
    job: string;
    error: string;
    at_label: string | null;
}

interface LogError {
    at: string;
    at_label: string;
    level: string;
    message: string;
}

interface Health {
    checked_at: string;
    checked_label: string;
    cache_minutes: number;
    cloudwatch: { connected: boolean; reason: 'disabled' | 'error' | null; message: string | null };
    alarms: Alarm[];
    alarm_counts: Record<AlarmState, number>;
    metrics: Metric[];
    failed_jobs: { available: boolean; count: number; recent: FailedJob[] };
    recent_errors: LogError[];
}

const STATE_CHIP: Record<AlarmState, string> = {
    alarm: 'rd-chip--critical',
    no_data: '',
    ok: 'rd-chip--good',
};

/** A reading in its unit: "45%", "18.2 GB", "3 min", "1,284". */
function formatMetric(value: number, unit: MetricUnit): string {
    switch (unit) {
        case 'percent':
            return `${formatNumber(value, value > 0 && value < 10 ? 1 : 0)}%`;
        case 'bytes':
            return `${formatNumber(value / 1024 ** 3, 1)} GB`;
        case 'seconds':
            if (value < 60) return `${Math.round(value)} s`;
            if (value < 3600) return `${Math.round(value / 60)} min`;
            return `${formatNumber(value / 3600, 1)} h`;
        default:
            return compactNumber(Math.round(value));
    }
}

/**
 * The tile's points ready to draw: a count of events with no reading had
 * none (CloudWatch keeps no zeros), a gauge with no reading is a gap.
 */
function plotted(metric: Metric): (number | null)[] {
    return metric.summary === 'total' ? metric.points.map((point) => point ?? 0) : metric.points;
}

/** The tile's last three hours as a small line; the figure beside it says it all. */
function Sparkline({ metric }: { metric: Metric }) {
    const colors = chartColors(useTheme().theme);
    const points = plotted(metric);
    const known = points.filter((point) => point !== null).length;

    const options = useMemo<ChartOptions<'line'>>(
        () => ({
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: colors.tooltipBg,
                    titleColor: colors.ink,
                    bodyColor: colors.ink2,
                    borderColor: colors.tooltipBorder,
                    borderWidth: 1,
                    padding: 8,
                    displayColors: false,
                    titleFont: { family: colors.font, weight: 600 },
                    bodyFont: { family: colors.font },
                    callbacks: {
                        title: (items) => metric.labels[items[0]?.dataIndex ?? 0] ?? '',
                        label: (context) => formatMetric(Number(context.parsed.y), metric.unit),
                    },
                },
            },
            scales: {
                x: { display: false },
                y: { display: false, beginAtZero: metric.unit !== 'bytes' },
            },
            elements: {
                point: { radius: 0, hoverRadius: 3 },
                line: { borderWidth: 2, tension: 0.3 },
            },
        }),
        [colors, metric.labels, metric.unit],
    );

    if (known < 2) return null;

    const data = {
        labels: metric.labels,
        datasets: [
            {
                data: points,
                borderColor: colors.brand,
                backgroundColor: `${colors.brand}1A`,
                fill: 'start' as const,
                spanGaps: true,
            },
        ],
    };

    return (
        <div className="sh-spark" aria-hidden="true">
            <Line data={data} options={options} />
        </div>
    );
}

/** The uptime check failed last time it ran. */
function downNow(metric: Metric): boolean {
    const known = metric.points.filter((point): point is number => point !== null);
    return metric.summary === 'uptime' && known.length > 0 && known[known.length - 1] === 0;
}

/** What goes under a tile's figure. */
function metricNote(metric: Metric, connected: boolean): string {
    if (!connected) return 'Not connected';
    if (!metric.set_up) return 'Not set up here';
    if (metric.parts) return `${compactNumber(metric.parts[0] ?? 0)} in · ${compactNumber(metric.parts[1] ?? 0)} out`;
    if (metric.summary === 'uptime') {
        if (metric.value === null) return 'No checks in the last 3 hours';
        return downNow(metric) ? 'Down at the last check' : 'Of checks in the last 3 hours';
    }
    if (metric.value === null) return 'No readings in the last 3 hours';
    if (metric.summary === 'total') return 'In the last 3 hours';

    const known = metric.points.filter((point): point is number => point !== null);
    if (metric.unit === 'bytes') return `Lowest ${formatMetric(Math.min(...known), metric.unit)}`;

    return `Highest ${formatMetric(Math.max(...known), metric.unit)}`;
}

function MetricTile({ metric, connected }: { metric: Metric; connected: boolean }) {
    const down = connected && downNow(metric);

    return (
        <KpiTile
            icon={metric.icon}
            tone={metric.in_alarm || down ? 'critical' : metric.set_up && connected ? 'brand' : 'neutral'}
            label={metric.label}
            value={metric.value === null ? '—' : formatMetric(metric.value, metric.unit)}
            note={metricNote(metric, connected)}
            aside={connected ? <Sparkline metric={metric} /> : undefined}
            foot={
                metric.in_alarm || down ? (
                    <span className="rd-status rd-status--critical">
                        <i className="mdi mdi-alert-outline" aria-hidden="true" />
                        {down ? 'Website down' : 'In alarm'}
                    </span>
                ) : undefined
            }
        />
    );
}

function AlarmsPanel({ alarms, counts }: { alarms: Alarm[]; counts: Record<AlarmState, number> }) {
    return (
        <section className="rd-panel" aria-labelledby="alarms-title">
            <div className="rd-panel__head">
                <div>
                    <h2 id="alarms-title" className="rd-panel__title">
                        Alarms
                    </h2>
                    <p className="rd-panel__sub">
                        Set up in CloudWatch. Each one emails the team when it goes off and again when it clears.
                    </p>
                </div>
                <div className="sh-counts">
                    <span className={clsx('rd-chip', STATE_CHIP.alarm)}>
                        <span className="rd-dot" />
                        {counts.alarm} in alarm
                    </span>
                    <span className={clsx('rd-chip', STATE_CHIP.ok)}>
                        <span className="rd-dot" />
                        {counts.ok} OK
                    </span>
                    <span className="rd-chip">
                        <span className="rd-dot rd-dot--hollow" />
                        {counts.no_data} no data
                    </span>
                </div>
            </div>

            {alarms.length === 0 ? (
                <p className="rd-empty">
                    <i className="mdi mdi-information-outline" aria-hidden="true" />
                    No alarms are set up for Ronda in CloudWatch yet.
                </p>
            ) : (
                <ul className="rd-rows sh-alarms">
                    {alarms.map((alarm) => (
                        <li key={alarm.name}>
                            <div className="sh-row">
                                <span className="sh-row__title">{alarm.label}</span>
                                <span className="sh-row__sub">
                                    {[alarm.condition, alarm.since_label && `Since ${alarm.since_label}`]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </div>
                            <span className={clsx('rd-chip', STATE_CHIP[alarm.state])}>
                                <span className={clsx('rd-dot', alarm.state === 'no_data' && 'rd-dot--hollow')} />
                                {alarm.state_label}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function FailedJobsPanel({ failed }: { failed: Health['failed_jobs'] }) {
    const more = failed.count - failed.recent.length;

    return (
        <section className="rd-panel rd-span-5" aria-labelledby="failed-title">
            <div className="rd-panel__head">
                <div>
                    <h2 id="failed-title" className="rd-panel__title">
                        Failed jobs
                    </h2>
                    <p className="rd-panel__sub">
                        Background jobs that ran out of tries. They stay here until they are retried or cleared on the
                        server.
                    </p>
                </div>
                {failed.available && (
                    <span className={clsx('rd-chip', failed.count > 0 ? 'rd-chip--critical' : 'rd-chip--good')}>
                        <span className="rd-dot" />
                        {failed.count > 0 ? pluralize(failed.count, 'failed job') : 'None'}
                    </span>
                )}
            </div>

            {!failed.available ? (
                <p className="rd-notice">
                    <i className="mdi mdi-alert-outline" aria-hidden="true" />
                    The failed jobs couldn’t be read from the database.
                </p>
            ) : failed.count === 0 ? (
                <p className="rd-empty">
                    <i className="mdi mdi-check-circle-outline" aria-hidden="true" />
                    No failed jobs.
                </p>
            ) : (
                <>
                    <ul className="rd-rows sh-list">
                        {failed.recent.map((job) => (
                            <li key={job.id}>
                                <div className="sh-row">
                                    <span className="sh-row__title">{job.job}</span>
                                    {job.at_label && <span className="sh-row__sub">Failed {job.at_label}</span>}
                                    <span className="sh-row__message">{job.error}</span>
                                </div>
                            </li>
                        ))}
                    </ul>
                    {more > 0 && <p className="sh-more">and {pluralize(more, 'older one')}</p>}
                </>
            )}
        </section>
    );
}

function RecentErrorsPanel({ errors }: { errors: LogError[] }) {
    return (
        <section className="rd-panel rd-span-7" aria-labelledby="errors-title">
            <div className="rd-panel__head">
                <div>
                    <h2 id="errors-title" className="rd-panel__title">
                        Recent errors
                    </h2>
                    <p className="rd-panel__sub">
                        The newest errors in this server’s log files, newest first. First line only.
                    </p>
                </div>
            </div>

            {errors.length === 0 ? (
                <p className="rd-empty">
                    <i className="mdi mdi-check-circle-outline" aria-hidden="true" />
                    No errors in the log files.
                </p>
            ) : (
                <ul className="rd-rows sh-list">
                    {errors.map((error, index) => (
                        <li key={`${error.at}-${index}`}>
                            <div className="sh-row">
                                <span className="sh-row__sub">
                                    <time dateTime={error.at}>{error.at_label}</time>
                                    {error.level !== 'Error' && (
                                        <span className="rd-chip rd-chip--critical ms-2">{error.level}</span>
                                    )}
                                </span>
                                <span className="sh-row__message">{error.message}</span>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/** The demo tools' state (App\Services\Cloud\DemoTools), read fresh on every visit. */
interface DemoState {
    enabled: boolean;
    outage_minutes: number;
    /** While a demo outage runs: until when, and that time in words. */
    outage_until: string | null;
    outage_label: string | null;
    /** Jobs go through a queue here (SQS); with sync there is nothing to show. */
    queue: boolean;
}

type DemoAction = 'error' | 'outage' | 'outageEnd' | 'failingJob';

const DEMO_ROUTES: Record<DemoAction, string> = {
    error: 'systemHealth.demo.error',
    outage: 'systemHealth.demo.outage',
    outageEnd: 'systemHealth.demo.outageEnd',
    failingJob: 'systemHealth.demo.failingJob',
};

/**
 * Set off Ronda's alerts on purpose, to show the AWS monitoring working
 * (the viva) without opening a terminal. Each one is harmless and ends by itself.
 */
function DemoPanel({ demo }: { demo: DemoState }) {
    const [busy, setBusy] = useState<DemoAction | null>(null);

    const run = (action: DemoAction) => {
        router.post(
            route(DEMO_ROUTES[action]),
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(action),
                onFinish: () => setBusy(null),
            },
        );
    };

    const button = (action: DemoAction, label: string, icon: string, disabled = false) => (
        <button
            type="button"
            className="rd-btn"
            disabled={busy !== null || disabled}
            onClick={() => run(action)}
        >
            {busy === action ? (
                <span className="spinner-border spinner-border-sm" aria-hidden="true" />
            ) : (
                <i className={`mdi ${icon}`} aria-hidden="true" />
            )}
            {label}
        </button>
    );

    return (
        <section className="rd-panel" aria-labelledby="demo-title">
            <div className="rd-panel__head">
                <div>
                    <h2 id="demo-title" className="rd-panel__title">
                        Demo tools
                    </h2>
                    <p className="rd-panel__sub">
                        Set off the alerts on purpose, to show them working. Each is harmless and ends by itself; the
                        emails go to the <code>ronda-alerts</code> topic.
                    </p>
                </div>
            </div>

            <ul className="rd-rows sh-list sh-demo">
                <li>
                    <div className="sh-row">
                        <span className="sh-row__title">Log a test error</span>
                        <span className="sh-row__message">
                            Writes one error line. The <strong>ronda-error-alerts</strong> Lambda emails it within about
                            a minute, and the <strong>ronda-laravel-errors</strong> alarm goes off within about two. It
                            also tops Recent errors above.
                        </span>
                    </div>
                    {button('error', 'Log a test error', 'mdi-bug-outline')}
                </li>
                <li>
                    <div className="sh-row">
                        <span className="sh-row__title">
                            Fail the uptime check
                            {demo.outage_until && (
                                <span className="rd-chip rd-chip--critical ms-2">
                                    <span className="rd-dot" />
                                    Failing until <time dateTime={demo.outage_until}>{demo.outage_label}</time>
                                </span>
                            )}
                        </span>
                        <span className="sh-row__message">
                            For {pluralize(demo.outage_minutes, 'minute')}, <code>/up</code> answers “down” while the
                            site keeps working. Press <strong>Test</strong> twice on the <strong>ronda-uptime</strong>{' '}
                            Lambda, or wait for its 5-minute schedule, for the “Ronda is down” email; end it for
                            “Ronda is back up”.
                        </span>
                    </div>
                    {demo.outage_until
                        ? button('outageEnd', 'End it now', 'mdi-stop-circle-outline')
                        : button('outage', `Start a ${demo.outage_minutes}-minute outage`, 'mdi-lan-disconnect')}
                </li>
                <li>
                    <div className="sh-row">
                        <span className="sh-row__title">Queue a job that fails</span>
                        <span className="sh-row__message">
                            {demo.queue ? (
                                <>
                                    Goes through <strong>Amazon SQS</strong> to the worker, which tries it three times
                                    over about half a minute, then lists it under Failed jobs. Press Refresh to see it.
                                </>
                            ) : (
                                <>Jobs run inside the request here (no queue), so there is nothing to show.</>
                            )}
                        </span>
                    </div>
                    {button('failingJob', 'Queue a failing job', 'mdi-tray-alert', !demo.queue)}
                </li>
            </ul>
        </section>
    );
}

/** Admin → System health: what CloudWatch says about Ronda, plus Ronda's own failed jobs and errors. */
export default function SystemHealth({ health, demo }: { health: Health; demo: DemoState }) {
    const [refreshing, setRefreshing] = useState(false);
    const { connected, message } = health.cloudwatch;

    const refresh = () => {
        router.post(
            route('systemHealth.refresh'),
            {},
            {
                preserveScroll: true,
                onStart: () => setRefreshing(true),
                onFinish: () => setRefreshing(false),
            },
        );
    };

    return (
        <AppLayout title="System health">
            <SurfacePage>
                <PageHeader
                    crumbs={[{ label: 'Home', href: '/index' }, { label: 'Admin' }, { label: 'System health' }]}
                    title="System health"
                    lede="Ronda’s server, database, background jobs and errors, read from Amazon CloudWatch."
                    meta={
                        <>
                            <span className="rd-chip">
                                <i className="mdi mdi-clock-outline" aria-hidden="true" />
                                Last checked <time dateTime={health.checked_at}>{health.checked_label}</time>
                            </span>
                            <span>Readings are kept for {pluralize(health.cache_minutes, 'minute')}.</span>
                        </>
                    }
                    actions={
                        <button
                            type="button"
                            className="rd-btn rd-btn--lg"
                            disabled={refreshing}
                            onClick={refresh}
                            title="Ask CloudWatch again now"
                        >
                            {refreshing ? (
                                <span className="spinner-border spinner-border-sm" aria-hidden="true" />
                            ) : (
                                <i className="mdi mdi-refresh" aria-hidden="true" />
                            )}
                            Refresh
                        </button>
                    }
                />

                {!connected && (
                    <div className="rd-notice" role="status">
                        <i className="mdi mdi-cloud-off-outline" aria-hidden="true" />
                        <div>
                            <strong>CloudWatch isn’t connected here.</strong> {message} Failed jobs and recent errors
                            below come from Ronda itself.
                        </div>
                    </div>
                )}

                {connected && <AlarmsPanel alarms={health.alarms} counts={health.alarm_counts} />}

                <section aria-labelledby="readings-title" className="sh-readings">
                    <div>
                        <h2 id="readings-title" className="sh-readings__title">
                            Last three hours
                        </h2>
                        <p className="sh-readings__sub">Five-minute readings. Claude tokens count from midnight.</p>
                    </div>
                    <div className="rd-kpis rd-kpis--pair">
                        {health.metrics.map((metric) => (
                            <MetricTile key={metric.key} metric={metric} connected={connected} />
                        ))}
                    </div>
                </section>

                <div className="rd-grid rd-grid--stretch">
                    <FailedJobsPanel failed={health.failed_jobs} />
                    <RecentErrorsPanel errors={health.recent_errors} />
                </div>

                {demo.enabled && <DemoPanel demo={demo} />}
            </SurfacePage>
        </AppLayout>
    );
}
