<?php

namespace App\Console\Commands;

use App\Models\FeedbackAttachment;
use App\Models\HymnAudio;
use App\Models\HymnSolfa;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

#[Signature('uec:media:to-cloudinary {--from=local : Disk the files are on now (local or s3)} {--dry-run : List what would be copied}')]
#[Description('Copy existing private media (hymn audio, solfa scans, feedback attachments) to the cloudinary disk')]
class MoveMediaToCloudinary extends Command
{
    public function handle(): int
    {
        $from = (string) $this->option('from');
        if ($from === 'cloudinary' || ! config("filesystems.disks.{$from}")) {
            $this->error("Unknown source disk: {$from}");

            return self::FAILURE;
        }

        $source = Storage::disk($from);
        $target = Storage::disk('cloudinary');
        $dry = (bool) $this->option('dry-run');
        $copied = $missing = $failed = 0;

        // Paths stay the same on the new disk, so hymn rows need no update. Feedback rows record their disk.
        $items = HymnAudio::query()->pluck('storage_path')
            ->merge(HymnSolfa::query()->whereNotNull('image_path')->pluck('image_path'))
            ->map(fn ($path) => [$path, null])
            ->merge(FeedbackAttachment::query()->where('disk', $from)->get(['id', 'path'])->map(fn ($a) => [$a->path, $a->id]))
            ->reject(fn ($item) => str_starts_with((string) $item[0], 'https://'));

        foreach ($items as [$path, $attachmentId]) {
            if (! $source->exists($path)) {
                $this->warn("missing  {$path}");
                $missing++;

                continue;
            }
            if ($dry) {
                $this->line("would copy  {$path}");
                $copied++;

                continue;
            }

            try {
                $target->writeStream($path, $source->readStream($path));
                if ($attachmentId) {
                    FeedbackAttachment::query()->whereKey($attachmentId)->update(['disk' => 'cloudinary']);
                }
                $this->line("copied   {$path}");
                $copied++;
            } catch (Throwable $e) {
                $this->error("failed   {$path}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->newLine();
        $this->info(sprintf('%s %d, missing %d, failed %d. Originals on "%s" were not deleted.', $dry ? 'Would copy' : 'Copied', $copied, $missing, $failed, $from));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
