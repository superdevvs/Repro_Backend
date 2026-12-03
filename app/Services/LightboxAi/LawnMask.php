<?php

namespace App\Services\LightboxAi;

use App\Exceptions\{EnhancementInputException, LawnSelectionRequired, StudioProviderException};
use App\Services\IguideLab\LabMachineSegmentationTransport;

/** Find existing turf before requesting the paid lighting guide. Retain a separate SAM receipt across retries. */
class LawnMask
{
    private const STEP = 'lawn_segmentation';
    private const LIMIT = 4;

    public function __construct(private LabMachineSegmentationTransport $transport) {}

    public function detect(EditProgress $progress, string $sourceBytes): ?string
    {
        $account = hash('sha256', (string) config('services.fal.key'));
        $progress->verifyAccount(self::STEP, $account);
        $saved = $progress->get(self::STEP);
        if (! $saved) {
            if (! $this->transport->ready()) throw new EnhancementInputException('The lawn selection service is unavailable.');
            $jpeg = EditFiles::jpeg($sourceBytes, 1600);
            [$width, $height] = EditFiles::dimensions($jpeg);
            $progress->begin(self::STEP, 'fal', LabMachineSegmentationTransport::MODEL, $account);
            $receipt = $this->transport->submit(self::payload($jpeg), private: true);
            if ($receipt['status'] === 'rejected') throw new LawnSelectionRequired;
            if ($receipt['status'] === 'received') $progress->confirm(self::STEP, [
                'id' => $receipt['providerRequestId'], 'width' => $width, 'height' => $height,
            ]);
            $saved = $progress->get(self::STEP);
        }
        if (empty($saved['id'])) throw new StudioProviderException('The lawn selection request has not been confirmed.', true);
        $status = $this->transport->poll($saved['id']);
        if ($status === null) return null;
        if ($status['status'] !== 'completed') throw new LawnSelectionRequired;
        return $this->coverage($status['result'], $saved['width'], $saved['height']);
    }

    public static function payload(string $jpeg, string $tool = 'green-grass'): array
    {
        return ['image_url' => 'data:image/jpeg;base64,'.base64_encode($jpeg),
            'prompt' => $tool === 'sky-replacement' ? 'sky' : 'grass lawn', 'apply_mask' => false, 'output_format' => 'png',
            'return_multiple_masks' => true, 'max_masks' => self::LIMIT, 'include_scores' => true, 'include_boxes' => false];
    }

    public function coverage(array $result, int $width, int $height, string $tool = 'green-grass'): string
    {
        $masks = $result['masks'] ?? [];
        if (! is_array($masks) || ! array_is_list($masks) || count($masks) > self::LIMIT || ! $masks
            || min($width, $height) < 1 || max($width, $height) > 1600) throw new LawnSelectionRequired;
        $coverage = imagecreate($width, $height);
        imagecolorallocate($coverage, 0, 0, 0);
        $white = imagecolorallocate($coverage, 255, 255, 255);
        $pixels = 0;
        $foreground = 0;
        foreach ($masks as $i => $mask) {
            $score = $result['scores'][$i] ?? $result['metadata'][$i]['score'] ?? null;
            if (! is_numeric($score) || $score < 0.78 || $score > 1) continue;
            if (! is_string($mask['url'] ?? null)) throw new LawnSelectionRequired;
            $bytes = $this->transport->mask($mask['url']);
            $size = @getimagesizefromstring($bytes);
            if (! $size || $size[0] !== $width || $size[1] !== $height || $size[2] !== IMAGETYPE_PNG) throw new LawnSelectionRequired;
            $image = @imagecreatefromstring($bytes);
            if (! $image) throw new LawnSelectionRequired;
            if (! imageistruecolor($image)) imagepalettetotruecolor($image);
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $rgba = imagecolorat($image, $x, $y);
                    $red = ($rgba >> 16) & 255;
                    if (($rgba >> 24) !== 0 || abs($red - (($rgba >> 8) & 255)) > 2 || abs($red - ($rgba & 255)) > 2) throw new LawnSelectionRequired;
                    if ($red < 128 || imagecolorat($coverage, $x, $y) === $white) continue;
                    imagesetpixel($coverage, $x, $y, $white);
                    $pixels++;
                    if ($tool === 'sky-replacement' ? $y < $height * 0.6 : $y >= $height * 0.4) $foreground++;
                }
            }
        }
        $area = $pixels / ($width * $height);
        if ($area < 0.008 || $area > 0.9 || $foreground < $pixels * 0.6) throw new LawnSelectionRequired;
        ob_start();
        imagepng($coverage);
        return ob_get_clean();
    }
}
