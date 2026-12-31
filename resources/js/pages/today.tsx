import { Head, router, usePage, usePoll } from '@inertiajs/react';
import {
    Bot,
    GitCommitHorizontal,
    GitMerge,
    GitPullRequest,
    GitPullRequestClosed,
    Pause,
    Play,
} from 'lucide-react';
import type { ElementType } from 'react';
import { useEffect, useRef, useState } from 'react';
import {
    count,
    hourLabel,
    Lines,
    TodayPeople,
} from '@/components/today-activities';
import type { TodayPerson, TodaySummary } from '@/components/today-activities';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatTime } from '@/lib/time';
import { cn } from '@/lib/utils';
import { dashboard, today } from '@/routes';

// ─── Types ───────────────────────────────────────────────────────────────────

type FeedEvent = {
    id: string;
    type: 'commit' | 'opened' | 'merged' | 'closed' | 'review';
    at: string;
    actor: string | null;
    title: string;
    repository: string | null;
    url: string | null;
    additions: number;
    deletions: number;
    verdict: string | null;
};

type Filters = { search: string; repo_id: string; sort: string };

type Props = {
    summary: TodaySummary;
    /** Commits in each hour of the viewer's day. */
    hours: number[];
    people: {
        data: TodayPerson[];
        pagination: {
            current_page: number;
            last_page: number;
            total: number;
            from: number | null;
            to: number | null;
        };
    };
    feed: FeedEvent[];
    updated_at: string;
    filters: Filters;
    repositories: { id: string; full_name: string }[];
};

// ─── Config ──────────────────────────────────────────────────────────────────

const REFRESH_MS = 15_000;
const SEARCH_DELAY_MS = 300;
const ALL_REPOSITORIES = 'all';

const sortOptions = [
    { value: 'recent', label: 'Latest commit' },
    { value: 'first', label: 'Earliest start' },
    { value: 'commits', label: 'Most commits' },
    { value: 'lines', label: 'Most lines changed' },
];

const eventConfig: Record<
    FeedEvent['type'],
    { icon: ElementType; action: string }
> = {
    commit: { icon: GitCommitHorizontal, action: 'committed' },
    opened: { icon: GitPullRequest, action: 'opened a PR' },
    merged: { icon: GitMerge, action: 'merged a PR' },
    closed: { icon: GitPullRequestClosed, action: 'PR closed' },
    review: { icon: Bot, action: 'PullLens reviewed' },
};

// ─── Sub-components ──────────────────────────────────────────────────────────

function Totals({ summary }: { summary: TodaySummary }) {
    const items = [
        { label: 'People', value: summary.people },
        { label: 'Commits', value: summary.commits },
        { label: 'Repositories', value: summary.repositories },
        { label: 'PRs opened', value: summary.prs_opened },
        { label: 'PRs merged', value: summary.prs_merged },
        { label: 'Lines added', value: summary.additions },
        { label: 'Lines removed', value: summary.deletions },
    ];

    return (
        <dl className="grid grid-cols-2 gap-x-6 gap-y-5 sm:grid-cols-4 xl:grid-cols-7">
            {items.map((item) => (
                <div key={item.label} className="flex flex-col-reverse">
                    <dt className="text-xs text-muted-foreground">
                        {item.label}
                    </dt>
                    <dd className="text-2xl font-semibold tracking-tight">
                        {item.value.toLocaleString()}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function HourChart({
    hours,
    updatedAt,
}: {
    hours: number[];
    updatedAt: string;
}) {
    const max = Math.max(...hours, 1);
    const busiest = hours.indexOf(Math.max(...hours));
    const currentHour = Number(updatedAt.slice(11, 13));

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-sm font-medium">
                    <h2>Commits by hour</h2>
                </CardTitle>
            </CardHeader>
            <CardContent>
                <ol className="grid h-36 grid-cols-24">
                    {hours.map((commits, hour) => {
                        const label = `${hourLabel(hour * 60)}: ${count(commits, 'commit')}`;

                        return (
                            <li
                                key={hour}
                                title={label}
                                className="group flex min-w-0 flex-col"
                            >
                                <span className="sr-only">{label}</span>
                                <div
                                    aria-hidden="true"
                                    className="flex flex-1 flex-col items-center justify-end border-b group-hover:bg-muted/50"
                                >
                                    <span
                                        className={cn(
                                            'pb-1 text-xs tabular-nums group-hover:visible',
                                            hour !== busiest && 'invisible',
                                        )}
                                    >
                                        {commits > 0 &&
                                            commits.toLocaleString()}
                                    </span>
                                    <span
                                        className="w-[calc(100%-2px)] max-w-6 rounded-t bg-emerald-600 dark:bg-emerald-500"
                                        style={{
                                            height: `${(commits / max) * 75}%`,
                                            minHeight: commits > 0 ? 2 : 0,
                                        }}
                                    />
                                </div>
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'h-5 pt-1 text-xs whitespace-nowrap',
                                        hour === currentHour
                                            ? 'font-medium text-foreground'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    {hour % 6 === 0 && hourLabel(hour * 60)}
                                </span>
                            </li>
                        );
                    })}
                </ol>
            </CardContent>
        </Card>
    );
}

function Feed({ events, timezone }: { events: FeedEvent[]; timezone: string }) {
    return (
        <Card className="xl:sticky xl:top-4">
            <CardHeader>
                <CardTitle className="text-sm font-medium">
                    <h2>Latest events</h2>
                </CardTitle>
            </CardHeader>
            <CardContent>
                {events.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nothing yet today. Commits, pull requests and reviews
                        show up here as they arrive.
                    </p>
                ) : (
                    <ol
                        tabIndex={0}
                        aria-label="Latest events"
                        className="-mx-2 max-h-[36rem] space-y-4 overflow-y-auto px-2 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        {events.map((event) => {
                            const { icon: Icon, action } =
                                eventConfig[event.type];

                            return (
                                // Keyed by event, so only new arrivals fade in on a refresh.
                                <li
                                    key={event.id}
                                    className="flex animate-in gap-3 text-sm duration-500 fade-in motion-reduce:animate-none"
                                >
                                    <Icon className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                    <div className="min-w-0 flex-1">
                                        <p className="flex items-baseline justify-between gap-3 text-xs text-muted-foreground">
                                            <span className="min-w-0 truncate">
                                                {event.actor ? (
                                                    <>
                                                        <span className="font-medium text-foreground">
                                                            {event.actor}
                                                        </span>{' '}
                                                        {action}
                                                    </>
                                                ) : event.type === 'merged' ? (
                                                    'PR merged'
                                                ) : (
                                                    action
                                                )}
                                            </span>
                                            <time
                                                dateTime={event.at}
                                                className="shrink-0 tabular-nums"
                                            >
                                                {formatTime(event.at, timezone)}
                                            </time>
                                        </p>
                                        {event.url ? (
                                            <a
                                                href={event.url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="line-clamp-2 break-words underline-offset-4 hover:underline"
                                            >
                                                {event.title}
                                            </a>
                                        ) : (
                                            <p className="line-clamp-2 break-words">
                                                {event.title}
                                            </p>
                                        )}
                                        <p className="flex justify-between gap-3 text-xs text-muted-foreground">
                                            <span className="min-w-0 truncate">
                                                {event.repository}
                                            </span>
                                            {event.verdict ?? (
                                                <Lines
                                                    additions={event.additions}
                                                    deletions={event.deletions}
                                                />
                                            )}
                                        </p>
                                    </div>
                                </li>
                            );
                        })}
                    </ol>
                )}
            </CardContent>
        </Card>
    );
}

// ─── Main component ──────────────────────────────────────────────────────────

export default function Today({
    summary,
    hours,
    people,
    feed,
    updated_at,
    filters,
    repositories,
}: Props) {
    const { timezone } = usePage().props;
    const [live, setLive] = useState(true);
    const [search, setSearch] = useState(filters.search);
    const searchTimer = useRef<ReturnType<typeof setTimeout>>(undefined);
    const { pagination } = people;

    // Slows down by itself while the tab is in the background.
    const { start, stop } = usePoll(REFRESH_MS, {
        only: ['summary', 'hours', 'people', 'feed', 'updated_at'],
    });

    useEffect(() => () => clearTimeout(searchTimer.current), []);

    function toggleLive() {
        if (live) {
            stop();
        } else {
            router.reload();
            start();
        }

        setLive(!live);
    }

    /** Apply filters; anything but a page change starts again from the first page. */
    function visit(changes: Partial<Filters> & { page?: number }) {
        clearTimeout(searchTimer.current);
        // A refresh already on its way carries the old filters and would undo this.
        router.cancelAll({ sync: false, prefetch: false });

        const next = { ...filters, search, page: undefined, ...changes };

        router.get(
            today().url,
            {
                search: next.search.trim() || undefined,
                repo_id: next.repo_id || undefined,
                sort: next.sort === 'recent' ? undefined : next.sort,
                page: next.page && next.page > 1 ? next.page : undefined,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }

    function handleSearch(value: string) {
        setSearch(value);
        clearTimeout(searchTimer.current);
        searchTimer.current = setTimeout(
            () => visit({ search: value }),
            SEARCH_DELAY_MS,
        );
    }

    return (
        <>
            <Head title="Today Activities" />

            <div className="flex flex-1 flex-col gap-4 p-4 md:gap-6 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="space-y-1">
                        <h1 className="text-xl font-semibold tracking-tight">
                            Today Activities
                        </h1>
                        <p className="flex flex-wrap items-center gap-x-2 text-sm text-muted-foreground tabular-nums">
                            <span
                                className={cn(
                                    'size-2 rounded-full',
                                    live
                                        ? 'bg-emerald-500'
                                        : 'bg-muted-foreground',
                                )}
                            />
                            {live ? 'Live' : 'Paused'}, updated at{' '}
                            {new Date(updated_at).toLocaleTimeString(
                                undefined,
                                { timeZone: timezone },
                            )}{' '}
                            ({timezone})
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={filters.repo_id || ALL_REPOSITORIES}
                            onValueChange={(value) =>
                                visit({
                                    repo_id:
                                        value === ALL_REPOSITORIES ? '' : value,
                                })
                            }
                        >
                            <SelectTrigger
                                aria-label="Repository"
                                className="w-56"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL_REPOSITORIES}>
                                    All repositories
                                </SelectItem>
                                {repositories.map((repository) => (
                                    <SelectItem
                                        key={repository.id}
                                        value={repository.id}
                                    >
                                        {repository.full_name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Button variant="outline" onClick={toggleLive}>
                            {live ? <Pause /> : <Play />}
                            {live ? 'Pause' : 'Resume'}
                        </Button>
                    </div>
                </div>

                <Card>
                    <CardContent>
                        <Totals summary={summary} />
                    </CardContent>
                </Card>

                <HourChart hours={hours} updatedAt={updated_at} />

                <div className="grid items-start gap-4 md:gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
                    <Card>
                        <CardHeader>
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <CardTitle className="text-sm font-medium">
                                    <h2>People</h2>
                                </CardTitle>
                                <div className="flex flex-wrap gap-2">
                                    <Input
                                        type="search"
                                        aria-label="Search people"
                                        placeholder="Search people"
                                        value={search}
                                        onChange={(e) =>
                                            handleSearch(e.target.value)
                                        }
                                        className="w-48"
                                    />
                                    <Select
                                        value={filters.sort}
                                        onValueChange={(sort) =>
                                            visit({ sort })
                                        }
                                    >
                                        <SelectTrigger
                                            aria-label="Sort people by"
                                            className="w-48"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {sortOptions.map((option) => (
                                                <SelectItem
                                                    key={option.value}
                                                    value={option.value}
                                                >
                                                    {option.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>
                        </CardHeader>
                        <CardContent>
                            {people.data.length > 0 ? (
                                <TodayPeople
                                    people={people.data}
                                    summary={summary}
                                />
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    {filters.search
                                        ? `Nobody matching "${filters.search}" has committed today.`
                                        : 'No commits yet today. People appear here with their first push.'}
                                </p>
                            )}
                            {pagination.last_page > 1 && (
                                <nav
                                    aria-label="People pages"
                                    className="mt-6 flex flex-wrap items-center justify-between gap-3 border-t pt-4"
                                >
                                    <p className="text-sm text-muted-foreground tabular-nums">
                                        {pagination.from?.toLocaleString() ?? 0}{' '}
                                        to{' '}
                                        {pagination.to?.toLocaleString() ?? 0}{' '}
                                        of {pagination.total.toLocaleString()}
                                    </p>
                                    <div className="flex gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            disabled={
                                                pagination.current_page <= 1
                                            }
                                            onClick={() =>
                                                visit({
                                                    page:
                                                        pagination.current_page -
                                                        1,
                                                })
                                            }
                                        >
                                            Previous
                                        </Button>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            disabled={
                                                pagination.current_page >=
                                                pagination.last_page
                                            }
                                            onClick={() =>
                                                visit({
                                                    page:
                                                        pagination.current_page +
                                                        1,
                                                })
                                            }
                                        >
                                            Next
                                        </Button>
                                    </div>
                                </nav>
                            )}
                        </CardContent>
                    </Card>

                    <Feed events={feed} timezone={timezone} />
                </div>
            </div>
        </>
    );
}

Today.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Today Activities', href: today() },
    ],
};
