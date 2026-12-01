<?php

namespace App\Console\Commands;

use App\Exceptions\RatingUpdateException;
use App\Services\RatingUpdater;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class UpdateClassicCommand extends Command
{
    protected $signature = 'app:update-classic-command';

    protected $description = 'Обновление классического рейтинга учеников из ФШР';

    public function handle(RatingUpdater $updater): int
    {
        try {
            $run = $updater->run(['classic'], 'scheduled');
        } catch (RatingUpdateException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        } catch (\Throwable $exception) {
            Log::error('Не удалось начать автоматическое обновление классики', ['exception' => $exception]);
            $this->error('Не удалось начать обновление рейтинга. Подробности записаны в журнале.');
            return self::FAILURE;
        }

        match ($run->status) {
            'failed' => $this->error($run->summary()),
            'partial', 'warning' => $this->warn($run->summary()),
            default => $this->info($run->summary()),
        };

        return in_array($run->status, ['failed', 'warning'], true) ? self::FAILURE : self::SUCCESS;
    }
}
