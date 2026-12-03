import sys
import unittest
from pathlib import Path

import numpy as np
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "resources" / "lightbox-ai"))
from composite import compose_grass
from preset_styles import GOLDEN, TWILIGHT, finish_lighting


class PresetStyleTest(unittest.TestCase):
    def test_turf_finishes_are_distinct_and_keep_shadow_texture_and_unselected_pixels(self):
        height, width = 120, 160
        rows, cols = np.indices((height, width))
        grain = ((rows + cols) % 3) * 4 + rows // 10
        source = np.uint8([119, 112, 57] + grain[..., None])
        guide = np.uint8([83, 130, 55] + grain[..., None])
        mask = np.zeros((height, width), dtype=np.uint8)
        mask[10:-10, 15:-15] = 255
        medians = {}
        for style in ("natural", "spring", "deep", "sunlit"):
            result = compose_grass(Image.fromarray(source), Image.fromarray(guide), np.eye(3), Image.fromarray(mask), style)
            pixels = np.asarray(result)
            np.testing.assert_array_equal(pixels[mask == 0], source[mask == 0])
            self.assertGreater(pixels[20:-20, 25:-25, 1].std(), 2)
            medians[style] = np.median(pixels[20:-20, 25:-25], axis=(0, 1))
        for name, median in medians.items():
            for other, color in medians.items():
                if other != name:
                    self.assertGreater(np.abs(median - color).mean(), 5, (name, other))
        self.assertLess(medians["deep"].mean(), medians["natural"].mean())
        self.assertGreater(medians["sunlit"][0], medians["spring"][0])

    def test_lighting_grades_keep_endpoints_and_produce_different_midtone_palettes(self):
        samples = np.uint8([[[0, 0, 0], [255, 255, 255], [78, 93, 140], [222, 155, 96], [130, 123, 105]]])
        for grades in (GOLDEN, TWILIGHT):
            results = {"classic": samples.astype(float)}
            for name, grade in grades.items():
                rendered = np.array(finish_lighting(Image.fromarray(samples), grade))
                np.testing.assert_array_equal(rendered[:, :2], samples[:, :2])
                results[name] = rendered.astype(float)
            for name, output in results.items():
                for other, image in results.items():
                    if name != other:
                        self.assertGreater(np.abs(output[:, 2:] - image[:, 2:]).mean(), 4, (name, other))

    def test_golden_finishes_preserve_shaded_cream_paint(self):
        samples = np.uint8([[[145, 127, 113], [226, 164, 98]]])
        for name in ("honey", "peach"):
            result = np.array(finish_lighting(Image.fromarray(samples), GOLDEN[name], protect_paint=True))
            change = result.astype(float) - samples.astype(float)
            self.assertLess(np.ptp(change[0, 0]), 7, name)
            self.assertGreater(np.ptp(change[0, 1]), np.ptp(change[0, 0]) * 2, name)


if __name__ == "__main__":
    unittest.main()
