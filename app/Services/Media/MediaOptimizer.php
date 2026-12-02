<?php

namespace App\Services\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Shrinks an uploaded file in place: video through ffmpeg, photos through GD.
 *
 * Everything here works on a LOCAL temp copy and writes the result back to the
 * disk. ffmpeg cannot read an S3 object and GD cannot read a stream wrapper
 * reliably, so pulling the file down first is what keeps this working the day
 * CLEANING_MEDIA_DISK is switched to s3 — which is the likely answer to the
 * disk pressure that prompted all of this.
 */
class MediaOptimizer
{
    public function disk(): Filesystem
    {
        return Storage::disk((string) config('cleaning.media.disk', 'public'));
    }

    public function ffmpegAvailable(): bool
    {
        return $this->binaryWorks((string) config('cleaning.media.ffmpeg', 'ffmpeg'));
    }

    public function ffprobeAvailable(): bool
    {
        return $this->binaryWorks((string) config('cleaning.media.ffprobe', 'ffprobe'));
    }

    /**
     * Duration / dimensions of a video, read without decoding it.
     *
     * @return array{duration:int,width:int,height:int}|null null when ffprobe
     *         is missing or the file is not a video it understands.
     */
    public function probe(string $absolutePath): ?array
    {
        $ffprobe = (string) config('cleaning.media.ffprobe', 'ffprobe');

        if (!$this->binaryWorks($ffprobe)) {
            return null;
        }

        $process = new Process([
            $ffprobe,
            '-v', 'error',
            '-select_streams', 'v:0',
            '-show_entries', 'stream=width,height:format=duration',
            '-of', 'json',
            $absolutePath,
        ]);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        $json = json_decode($process->getOutput(), true);
        $stream = $json['streams'][0] ?? null;

        if (!$stream) {
            return null;
        }

        return [
            'duration' => (int) round((float) ($json['format']['duration'] ?? 0)),
            'width'    => (int) ($stream['width'] ?? 0),
            'height'   => (int) ($stream['height'] ?? 0),
        ];
    }

    /**
     * Re-encode a video to a small, web-friendly MP4.
     *
     * The flags, and why each one is there:
     *   scale=-2:H          drop to H pixels tall, keep the aspect ratio, and
     *                       force an even width (H.264 refuses odd dimensions)
     *   -crf N              the actual size lever; 28 at 720p is ~90% smaller
     *   -preset veryfast    a slower preset buys ~10% size for several times
     *                       the CPU, which a shared worker cannot spare
     *   -b:a 64k mono       speech-grade audio; nobody is judging the sound
     *   +faststart          moves the index to the front so the clip starts
     *                       playing before it has fully downloaded
     *   -map_metadata -1    strips camera metadata, GPS included
     *
     * @return array{width:int,height:int,duration:int}
     */
    public function transcodeVideo(string $input, string $output, int $maxHeight, int $crf): array
    {
        $ffmpeg = (string) config('cleaning.media.ffmpeg', 'ffmpeg');

        if (!$this->binaryWorks($ffmpeg)) {
            throw new RuntimeException('ffmpeg is not available on this machine.');
        }

        $process = new Process([
            $ffmpeg,
            '-y',
            '-i', $input,
            '-vf', "scale='-2:min({$maxHeight},ih)'",
            '-c:v', 'libx264',
            '-crf', (string) $crf,
            '-preset', 'veryfast',
            '-profile:v', 'high',
            '-pix_fmt', 'yuv420p',
            '-c:a', 'aac',
            '-b:a', '64k',
            '-ac', '1',
            '-movflags', '+faststart',
            '-map_metadata', '-1',
            $output,
        ]);
        $process->setTimeout((int) config('cleaning.media.timeout', 900));

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new RuntimeException('ffmpeg timed out: ' . $e->getMessage(), 0, $e);
        }

        if (!$process->isSuccessful() || !is_file($output) || filesize($output) === 0) {
            throw new RuntimeException('ffmpeg failed: ' . Str::limit($process->getErrorOutput(), 500));
        }

        return $this->probe($output) ?? ['width' => 0, 'height' => 0, 'duration' => 0];
    }

    /**
     * A single poster frame. Taken one second in, because frame zero of a phone
     * recording is usually a blurred floor mid-swing.
     */
    public function videoThumbnail(string $input, string $output, int $maxHeight): bool
    {
        $ffmpeg = (string) config('cleaning.media.ffmpeg', 'ffmpeg');

        if (!$this->binaryWorks($ffmpeg)) {
            return false;
        }

        $process = new Process([
            $ffmpeg,
            '-y',
            '-ss', '1',
            '-i', $input,
            '-frames:v', '1',
            '-vf', "scale='-2:min({$maxHeight},ih)'",
            '-q:v', '4',
            $output,
        ]);
        $process->setTimeout(120);
        $process->run();

        return $process->isSuccessful() && is_file($output) && filesize($output) > 0;
    }

    /**
     * Scale a photo down and re-encode it as JPEG.
     *
     * Pure GD — the extension is already in the worker image, and pulling in an
     * imaging library for "make it smaller" would be the larger change. Returns
     * null when the file is not an image GD can open, so the caller can keep
     * the original rather than lose it.
     *
     * @return array{width:int,height:int}|null
     */
    public function shrinkImage(string $input, string $output, int $maxEdge, int $quality = 80): ?array
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        $raw = @file_get_contents($input);
        if ($raw === false) {
            return null;
        }

        $image = @imagecreatefromstring($raw);
        unset($raw);

        if ($image === false) {
            return null;
        }

        $width  = imagesx($image);
        $height = imagesy($image);
        $scale  = min(1, $maxEdge / max($width, $height));

        $targetW = max(1, (int) round($width * $scale));
        $targetH = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($targetW, $targetH);
        // A transparent PNG sampled onto a fresh truecolor canvas comes out
        // black without this; white is what the photo was taken against.
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetW, $targetH, $width, $height);

        $ok = imagejpeg($canvas, $output, $quality);

        imagedestroy($image);
        imagedestroy($canvas);

        if (!$ok) {
            return null;
        }

        return ['width' => $targetW, 'height' => $targetH];
    }

    /**
     * Copy a stored file to a local temp file so the binaries can read it.
     * Returns the local path; the caller deletes it.
     */
    public function pullToTemp(string $storedPath, string $suffix = ''): string
    {
        $disk = $this->disk();

        // A local disk already has a real path — no point copying gigabytes.
        try {
            $direct = $disk->path($storedPath);
            if (is_file($direct)) {
                return $direct;
            }
        } catch (\Throwable) {
            // Not a local driver; fall through to the download below.
        }

        $temp = $this->tempPath($suffix ?: '.' . pathinfo($storedPath, PATHINFO_EXTENSION));
        $stream = $disk->readStream($storedPath);

        if ($stream === null || $stream === false) {
            throw new RuntimeException("Cannot read {$storedPath} from the media disk.");
        }

        $handle = fopen($temp, 'wb');
        stream_copy_to_stream($stream, $handle);
        fclose($handle);
        fclose($stream);

        return $temp;
    }

    public function tempPath(string $suffix = ''): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cleaning-media-' . Str::random(16) . $suffix;

        // Nothing is written yet; the caller (or a binary) creates it.
        return $path;
    }

    /** Was this temp file ours to delete, or the disk's own copy? */
    public function isTempPath(string $path): bool
    {
        return str_starts_with(basename($path), 'cleaning-media-');
    }

    private function binaryWorks(string $binary): bool
    {
        static $cache = [];

        if (array_key_exists($binary, $cache)) {
            return $cache[$binary];
        }

        $process = new Process([$binary, '-version']);
        $process->setTimeout(15);

        try {
            $process->run();
            return $cache[$binary] = $process->isSuccessful();
        } catch (\Throwable) {
            return $cache[$binary] = false;
        }
    }
}
