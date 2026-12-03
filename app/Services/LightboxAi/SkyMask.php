<?php

namespace App\Services\LightboxAi;

use RuntimeException;

class SkyMask
{
    public const TIMEOUT = 90;

    /** The worker emits this PNG text chunk immediately after IHDR, before the raster data. */
    public static function marked(string $prefix): bool
    {
        $text = "lightbox_sky_matte\x001";
        return str_contains($prefix, pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text)));
    }

    public function ready(): bool
    {
        $model = config('lightbox-ai.sky_model_path');
        return is_string($model) && is_file($model) && is_readable($model);
    }

    public static function orientedDimensions(string $path): array
    {
        [$w, $h, $type] = getimagesize($path);
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $info = @exif_read_data($path, 'IFD0', true);
            return in_array((int) ($info['IFD0']['Orientation'] ?? 1), [5, 6, 7, 8], true) ? [$h, $w] : [$w, $h];
        }
        $process = EditPython::run('photo_size.py', [$path], sys_get_temp_dir(), 30);
        $size = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful() || ($size !== [$w, $h] && $size !== [$h, $w])) {
            throw new RuntimeException('The oriented photo dimensions are unavailable.');
        }
        return $size;
    }

    /** Return the private soft matte, or null when no confident sky is present. */
    public function detect(string $jpeg): ?string
    {
        $scratch = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lightbox-sky-'.bin2hex(random_bytes(12));
        if (! mkdir($scratch, 0700)) throw new RuntimeException('The sky selection workspace is unavailable.');
        $input = $scratch.'/source.jpg';
        $output = $scratch.'/matte.png';
        try {
            if (file_put_contents($input, $jpeg) !== strlen($jpeg)) throw new RuntimeException('The sky selection source could not be saved.');
            $process = EditPython::run('sky_matte.py', [config('lightbox-ai.sky_model_path'), $input, $output], $scratch, self::TIMEOUT);
            if ($process->getExitCode() === 2 && trim($process->getOutput()) === 'no-sky') return null;
            if (! $process->isSuccessful()) throw new RuntimeException('The sky selector could not process this photo.');
            $bytes = is_file($output) ? file_get_contents($output) : false;
            $size = $bytes ? @getimagesizefromstring($bytes) : false;
            [$width, $height] = EditFiles::dimensions($jpeg);
            if ($size && $size[0] === $height && $size[1] === $width && $height !== $width) {
                [$width, $height] = self::orientedDimensions($input);
            }
            if (! $size || $size[0] !== $width || $size[1] !== $height || $size[2] !== IMAGETYPE_PNG || ! self::marked(substr($bytes, 0, 128))) {
                throw new RuntimeException('The sky selector produced an invalid matte.');
            }
            return $bytes;
        } finally {
            foreach ([$input, $output] as $path) if (is_file($path)) unlink($path);
            rmdir($scratch);
        }
    }
}
