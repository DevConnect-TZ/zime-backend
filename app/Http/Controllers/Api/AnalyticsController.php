<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Video;
use App\Models\VideoPlay;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AnalyticsController extends Controller
{
    /**
     * Play analytics for the admin dashboard: total lifetime views, per-day
     * counts for the last 30 days, and per-week counts for the last 12 weeks.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Unauthorized.');

        $today = Carbon::today();
        $dailySince = $today->copy()->subDays(29);
        $weeklySince = $today->copy()->subWeeks(11)->startOfWeek();

        // Views live on the videos table, so they stay available even when the
        // play history cannot be read (for example, before its migration runs).
        try {
            // Count per day in the database instead of loading every play.
            $dailyCounts = VideoPlay::query()
                ->where('played_at', '>=', $weeklySince)
                ->selectRaw('DATE(played_at) as day, COUNT(*) as plays')
                ->groupByRaw('DATE(played_at)')
                ->toBase()
                ->pluck('plays', 'day')
                ->map(fn ($plays) => (int) $plays);
            $totalPlays = (int) VideoPlay::query()->count();
            $topVideos = Video::query()
                ->withCount('plays')
                ->orderByDesc('plays_count')
                ->orderByDesc('views')
                ->limit(10)
                ->get();
            $playsAvailable = true;
        } catch (QueryException $e) {
            report($e);
            $dailyCounts = collect();
            $totalPlays = 0;
            $topVideos = Video::query()->orderByDesc('views')->limit(10)->get();
            $playsAvailable = false;
        }

        $weekOf = fn (Carbon $day) => $day->isoWeekYear().$this->padIsoWeek((int) $day->isoWeek());

        $weeklyCounts = $dailyCounts
            ->groupBy(fn (int $plays, string $day) => $weekOf(Carbon::parse($day)))
            ->map(fn (Collection $days) => $days->sum());

        $daily = $this->seriesCounts(
            $dailyCounts,
            fn (Carbon $day) => $day->toDateString(),
            $dailySince,
            30,
            fn (Carbon $day) => $day->addDay(),
        );

        $weekly = $this->seriesCounts(
            $weeklyCounts,
            $weekOf,
            $weeklySince,
            12,
            fn (Carbon $day) => $day->addWeek(),
        );

        return response()->json([
            'data' => [
                'totals' => [
                    'views' => (int) Video::query()->sum('views'),
                    'plays' => $totalPlays,
                    'videos' => (int) Video::query()->count(),
                ],
                'daily' => $daily,
                'weekly' => $weekly,
                'top_videos' => $topVideos->map(fn (Video $video) => [
                    'id' => $video->id,
                    'title' => $video->title,
                    'views' => (int) $video->views,
                    'plays' => (int) $video->plays_count,
                ]),
                'plays_available' => $playsAvailable,
            ],
        ]);
    }

    /**
     * Zero-fill a series across consecutive buckets so charts render without gaps.
     *
     * @param  Collection<string, int>  $counts
     * @param  callable(Carbon): string  $bucketOf  bucket label for a given date
     * @param  callable(Carbon): Carbon  $next  advance to the following bucket
     * @return array<int, array{label: string, plays: int}>
     */
    private function seriesCounts(Collection $counts, callable $bucketOf, Carbon $start, int $steps, callable $next): array
    {
        $out = [];
        $cursor = $start->copy();

        for ($i = 0; $i < $steps; $i++) {
            $label = $bucketOf($cursor);
            $out[] = ['label' => $label, 'plays' => $counts->get($label, 0)];
            $cursor = $next($cursor);
        }

        return $out;
    }

    private function padIsoWeek(int $week): string
    {
        return str_pad((string) $week, 2, '0', STR_PAD_LEFT);
    }
}
