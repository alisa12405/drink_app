<?php

namespace App\Console\Commands;

use App\Services\Recommendation\CollaborativeSignalService;
use App\Services\Recommendation\ContextPopularityService;
use Illuminate\Console\Command;

class ComputeRecommendationSignalsCommand extends Command
{
    protected $signature = 'recommendations:compute-signals';

    protected $description = 'Recompute offline Item-Item co-occurrence similarities and warm Redis context popularity cache.';

    public function handle(
        CollaborativeSignalService $collaborativeService,
        ContextPopularityService $contextPopularityService,
    ): int {
        $cfStats = $collaborativeService->recomputeSimilarities();
        $ctxStats = $contextPopularityService->warmCache();

        $this->info(sprintf(
            'Collaborative similarities computed: %d baskets, %d drinks, %d pairs stored.',
            $cfStats['baskets_analyzed'],
            $cfStats['drinks_processed'],
            $cfStats['pairs_stored'],
        ));
        $this->info(sprintf(
            'Context popularity cache warmed: %d buckets from %d completed orders.',
            $ctxStats['buckets_warmed'],
            $ctxStats['total_done_orders'],
        ));

        return self::SUCCESS;
    }
}
