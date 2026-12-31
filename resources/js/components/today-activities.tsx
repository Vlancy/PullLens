import { Link, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { useId, useState } from 'react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatTime } from '@/lib/time';
import { cn } from '@/lib/utils';
import { today } from '@/routes';

// ─── Types ───────────────────────────────────────────────────────────────────

type Commit = {
    sha: string;
    subject: string;
    repository: string | null;
    url: string | null;
    additions: number;
    deletions: number;
    committed_at: string | null;
};

export type TodayPerson = {
    author_login: string;
    author_name: string | null;
    author_avatar_url: string | null;
    commits: number;
    additions: number;
    deletions: number;
    prs_opened: number;
    prs_merged: number;
    /** The first few names; repositories_count has the full number. */
    repositories: string[];
    repositories_count: number;
    first_commit_at: string | null;
    last_commit_at: string | null;
    /** Newest first, capped by the server. */
    commit_times: string[];
    /** Newest first, capped by the server. */
    recent_commits: Commit[];
};

export type TodaySummary = {
    people: number;
    commits: number;
    repositories: number;
    additions: number;
    deletions: number;
    prs_opened: number;
    prs_merged: number;
    first_commit_at: string | null;
    last_commit_at: string | null;
};

type Axis = { start: number; end: number; ticks: number[]; now: number };

// ─── Helpers ─────────────────────────────────────────────────────────────────

/** The shortest stretch of day drawn, so one early commit does not fill the axis. */
const MIN_SPAN = 4 * 60;
const DAY = 24 * 60;

/** Shared by the hour labels and every row, so the commit marks line up. */
const COLUMNS =
    '@2xl:grid @2xl:grid-cols-[11rem_minmax(0,1fr)_10rem] @2xl:items-center @2xl:gap-x-6 @3xl:grid-cols-[13rem_minmax(0,1fr)_12rem] @3xl:gap-x-8';

export function count(n: number, one: string, many = `${one}s`): string {
    return `${n.toLocaleString()} ${n === 1 ? one : many}`;
}

/** Minutes since midnight, read off the viewer-local clock time the server sent. */
function minuteOfDay(iso: string): number {
    return Number(iso.slice(11, 13)) * 60 + Number(iso.slice(14, 16));
}

function currentMinute(timezone: string): number {
    const [hours, minutes] = new Date()
        .toLocaleTimeString('en-GB', {
            hour: '2-digit',
            minute: '2-digit',
            timeZone: timezone,
        })
        .split(':');

    return Number(hours) * 60 + Number(minutes);
}

export function hourLabel(minute: number): string {
    return new Date(Date.UTC(2000, 0, 1, minute / 60)).toLocaleTimeString(
        undefined,
        { hour: 'numeric', timeZone: 'UTC' },
    );
}

/** Whole hours from the first commit of the day until now. */
function buildAxis(first: string, last: string, now: number): Axis {
    let start = Math.floor(minuteOfDay(first) / 60) * 60;
    const latest = Math.ceil(Math.max(now, minuteOfDay(last)) / 60) * 60;
    const end = Math.min(DAY, Math.max(latest, start + MIN_SPAN));
    start = Math.min(start, end - MIN_SPAN);

    const step = Math.ceil((end - start) / 60 / 8) * 60;
    const ticks = [];

    for (let minute = start; minute <= end; minute += step) {
        ticks.push(minute);
    }

    return { start, end, ticks, now };
}

function position(minute: number, axis: Axis): string {
    return `${((minute - axis.start) / (axis.end - axis.start)) * 100}%`;
}

// ─── Sub-components ──────────────────────────────────────────────────────────

export function Lines({
    additions,
    deletions,
}: {
    additions: number;
    deletions: number;
}) {
    // Zero on both sides usually means the line counts have not been fetched yet.
    if (additions === 0 && deletions === 0) {
        return null;
    }

    return (
        <span className="whitespace-nowrap tabular-nums">
            <span className="text-emerald-700 dark:text-emerald-400">
                +{additions.toLocaleString()}
            </span>{' '}
            <span className="text-red-700 dark:text-red-400">
                −{deletions.toLocaleString()}
            </span>
        </span>
    );
}

function Timeline({
    person,
    axis,
    timezone,
}: {
    person: TodayPerson;
    axis: Axis;
    timezone: string;
}) {
    const minutes = person.commit_times.map(minuteOfDay);
    const first = minuteOfDay(person.first_commit_at ?? '');
    const last = minuteOfDay(person.last_commit_at ?? '');

    return (
        <div
            role="img"
            aria-label={`${count(person.commits, 'commit')} between ${formatTime(person.first_commit_at, timezone)} and ${formatTime(person.last_commit_at, timezone)}`}
            className="relative h-8"
        >
            {axis.ticks.map((tick) => (
                <span
                    key={tick}
                    className="absolute inset-y-0 w-px bg-border"
                    style={{ left: position(tick, axis) }}
                />
            ))}
            <span
                className="absolute top-1/2 h-1.5 -translate-y-1/2 rounded-full bg-emerald-500/25"
                style={{
                    left: position(first, axis),
                    right: `calc(100% - ${position(last, axis)})`,
                }}
            />
            {axis.now >= axis.start && (
                <span
                    className="absolute inset-y-0 border-l border-dashed border-foreground/50"
                    style={{ left: position(axis.now, axis) }}
                />
            )}
            {person.commit_times.map((time, i) => (
                <span
                    key={i}
                    title={formatTime(time, timezone)}
                    className="absolute top-1/2 h-5 w-1.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-emerald-600 ring-2 ring-card dark:bg-emerald-400"
                    style={{ left: position(minutes[i], axis) }}
                />
            ))}
        </div>
    );
}

function CommitItem({
    commit,
    timezone,
}: {
    commit: Commit;
    timezone: string;
}) {
    return (
        <li className="grid grid-cols-[4.5rem_minmax(0,1fr)] gap-x-3 py-2 text-sm sm:grid-cols-[4.5rem_minmax(0,1fr)_auto]">
            <span className="text-muted-foreground tabular-nums">
                {formatTime(commit.committed_at, timezone)}
            </span>
            <div className="min-w-0">
                {commit.url ? (
                    <a
                        href={commit.url}
                        target="_blank"
                        rel="noreferrer"
                        className="block truncate underline-offset-4 hover:underline"
                    >
                        {commit.subject}
                    </a>
                ) : (
                    <span className="block truncate">{commit.subject}</span>
                )}
                <span className="block truncate text-xs text-muted-foreground">
                    {commit.repository}
                </span>
            </div>
            <span className="col-start-2 text-xs sm:col-start-3 sm:text-right">
                <Lines
                    additions={commit.additions}
                    deletions={commit.deletions}
                />
            </span>
        </li>
    );
}

function PersonRow({
    person,
    axis,
    timezone,
}: {
    person: TodayPerson;
    axis: Axis;
    timezone: string;
}) {
    const [open, setOpen] = useState(false);
    const listId = useId();
    const name = person.author_name ?? person.author_login;
    const latest = person.recent_commits[0];
    const firstTime = formatTime(person.first_commit_at, timezone);
    const lastTime = formatTime(person.last_commit_at, timezone);
    const unnamed = person.repositories_count - person.repositories.length;
    const pullRequests = [
        person.prs_opened > 0 && `${count(person.prs_opened, 'PR')} opened`,
        person.prs_merged > 0 && `${count(person.prs_merged, 'PR')} merged`,
    ].filter(Boolean);

    return (
        <li className="py-5 last:pb-0">
            <div className={cn('space-y-4 @2xl:space-y-0', COLUMNS)}>
                <div className="flex min-w-0 items-center gap-3">
                    <Avatar className="size-10 shrink-0">
                        <AvatarImage
                            src={person.author_avatar_url ?? undefined}
                            alt=""
                        />
                        <AvatarFallback className="text-xs">
                            {name.slice(0, 2).toUpperCase()}
                        </AvatarFallback>
                    </Avatar>
                    <div className="min-w-0">
                        <p className="truncate text-sm font-medium">{name}</p>
                        <p className="text-xs text-muted-foreground tabular-nums">
                            {person.commits === 1
                                ? firstTime
                                : `${firstTime} to ${lastTime}`}
                        </p>
                    </div>
                </div>

                <Timeline person={person} axis={axis} timezone={timezone} />

                <div className="text-sm @2xl:text-right">
                    <p className="flex flex-wrap gap-x-3 @2xl:justify-end">
                        <span className="font-medium tabular-nums">
                            {count(person.commits, 'commit')}
                        </span>
                        <Lines
                            additions={person.additions}
                            deletions={person.deletions}
                        />
                    </p>
                    {pullRequests.length > 0 && (
                        <p className="text-xs text-muted-foreground">
                            {pullRequests.join(', ')}
                        </p>
                    )}
                </div>
            </div>

            <button
                type="button"
                aria-expanded={open}
                aria-controls={listId}
                onClick={() => setOpen(!open)}
                className="mt-3 flex w-full items-center gap-3 rounded-md bg-muted/50 px-3 py-2 text-left text-sm transition-colors hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <span className="min-w-0 flex-1 truncate">
                    {open ? (
                        `Commits in ${person.repositories.join(', ')}${unnamed > 0 ? ` and ${unnamed.toLocaleString()} more` : ''}`
                    ) : (
                        <>
                            <span className="text-muted-foreground">
                                Latest:{' '}
                            </span>
                            {latest?.subject}
                        </>
                    )}
                </span>
                <span className="hidden max-w-64 shrink-0 truncate text-xs text-muted-foreground sm:block">
                    {!open &&
                        (person.repositories_count === 1
                            ? person.repositories[0]
                            : count(
                                  person.repositories_count,
                                  'repository',
                                  'repositories',
                              ))}
                </span>
                <ChevronDown
                    className={cn(
                        'size-4 shrink-0 text-muted-foreground transition-transform motion-reduce:transition-none',
                        open && 'rotate-180',
                    )}
                />
            </button>

            <div id={listId} hidden={!open} className="px-3 pt-1">
                <ul className="divide-y">
                    {person.recent_commits.map((commit) => (
                        <CommitItem
                            key={`${commit.repository}-${commit.sha}`}
                            commit={commit}
                            timezone={timezone}
                        />
                    ))}
                </ul>
                {person.commits > person.recent_commits.length && (
                    <p className="pt-2 text-xs text-muted-foreground">
                        Showing the latest {person.recent_commits.length} of{' '}
                        {person.commits} commits.
                    </p>
                )}
            </div>
        </li>
    );
}

// ─── People list ─────────────────────────────────────────────────────────────

/**
 * People and their commits on one shared clock. The clock spans the whole team's day,
 * so it stays the same from one page of people to the next.
 */
export function TodayPeople({
    people,
    summary,
}: {
    people: TodayPerson[];
    summary: TodaySummary;
}) {
    const { timezone } = usePage().props;

    if (!summary.first_commit_at || !summary.last_commit_at) {
        return null;
    }

    const axis = buildAxis(
        summary.first_commit_at,
        summary.last_commit_at,
        currentMinute(timezone),
    );

    return (
        <div className="@container">
            <div aria-hidden="true" className={COLUMNS}>
                <div className="relative col-start-2 h-4 text-xs text-muted-foreground tabular-nums">
                    {axis.ticks.map((tick) => (
                        <span
                            key={tick}
                            className="absolute -translate-x-1/2 whitespace-nowrap even:hidden @lg:even:inline @2xl:even:hidden @3xl:even:inline"
                            style={{ left: position(tick, axis) }}
                        >
                            {hourLabel(tick)}
                        </span>
                    ))}
                </div>
            </div>
            <ul className="divide-y">
                {people.map((person) => (
                    <PersonRow
                        key={person.author_login}
                        person={person}
                        axis={axis}
                        timezone={timezone}
                    />
                ))}
            </ul>
        </div>
    );
}

// ─── Dashboard panel ─────────────────────────────────────────────────────────

/** The day's totals and whoever committed last; the full list has its own page. */
export function TodayActivities({
    people,
    summary,
}: {
    people: TodayPerson[];
    summary: TodaySummary;
}) {
    const { timezone } = usePage().props;

    return (
        <Card>
            <CardHeader>
                <div className="flex flex-wrap items-start justify-between gap-x-8 gap-y-3">
                    <div className="space-y-1.5">
                        <CardTitle className="text-base font-semibold">
                            <h2>Today Activities</h2>
                        </CardTitle>
                        <p className="text-xs text-muted-foreground">
                            Times in {timezone}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm tabular-nums">
                        {summary.people > 0 && (
                            <>
                                <span>
                                    {count(summary.people, 'person', 'people')}
                                </span>
                                <span>{count(summary.commits, 'commit')}</span>
                                <span>
                                    {count(
                                        summary.repositories,
                                        'repository',
                                        'repositories',
                                    )}
                                </span>
                                <Lines
                                    additions={summary.additions}
                                    deletions={summary.deletions}
                                />
                            </>
                        )}
                        <Button variant="outline" size="sm" asChild>
                            <Link href={today()}>Open live view</Link>
                        </Button>
                    </div>
                </div>
            </CardHeader>
            <CardContent>
                {people.length > 0 ? (
                    <>
                        <TodayPeople people={people} summary={summary} />
                        {summary.people > people.length && (
                            <p className="mt-5 text-xs text-muted-foreground">
                                Showing the {people.length} most recently active
                                of {summary.people.toLocaleString()} people.
                            </p>
                        )}
                    </>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        No commits yet today. People appear here with their
                        first push.
                    </p>
                )}
            </CardContent>
        </Card>
    );
}
