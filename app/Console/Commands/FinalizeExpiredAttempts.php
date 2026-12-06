<?php

namespace App\Console\Commands;

use App\Services\LMS\ExamAttemptFinalizer;
use Illuminate\Console\Command;

class FinalizeExpiredAttempts extends Command
{
    protected $signature = 'assessment:finalize-expired
        {--assessment=* : Limit to assessment id(s)}
        {--limit=0 : Max attempts (0 = all)}
        {--backfill : Also recompute summaries for submitted answers missing a summary}
        {--dry-run : Report only}';

    protected $description = 'Finalize exam attempts that expired without reaching /end and backfill missing assessment summaries';

    public function handle(ExamAttemptFinalizer $finalizer): int
    {
        $assessmentIds = collect($this->option('assessment'))
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $assessmentIds = empty($assessmentIds) ? null : $assessmentIds;
        $limit = max(0, (int) $this->option('limit'));
        $backfill = (bool) $this->option('backfill');

        if ($this->option('dry-run')) {
            $expired = $finalizer->countExpired($assessmentIds);
            $missing = $backfill ? $finalizer->countMissingSummaryBackfill($assessmentIds) : 0;

            $this->line('expired_candidates='.$expired.' backfill_candidates='.$missing);

            return self::SUCCESS;
        }

        $finalized = $finalizer->finalizeExpired($assessmentIds, $limit);
        $this->line('finalized='.$finalized);

        if ($backfill) {
            $backfilled = $finalizer->backfillMissingSummaries($assessmentIds, $limit);
            $this->line('backfilled_summaries='.$backfilled);
        }

        return self::SUCCESS;
    }
}
