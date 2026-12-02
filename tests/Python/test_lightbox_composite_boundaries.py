import sys
import unittest
from pathlib import Path

import cv2
import numpy as np
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "resources" / "lightbox-ai"))
from composite import compose_regions


class LightboxRegionBoundariesTest(unittest.TestCase):
    def test_sloped_polygon_edges_stay_inside_the_mask_across_strip_boundaries(self):
        width, height = 820, 770
        source = Image.new("RGB", (width, height), (40, 72, 36))
        donor = Image.new("RGB", (width, height), (190, 130, 82))
        regions = [
            [[.17, .06], [.33, .15], [.77, .91], [.05, .72]],
            [[.08, .26], [.75, .14], [.60, .90]],
        ]
        expected = np.zeros((height, width), np.uint8)
        for region in regions:
            contour = np.rint(np.asarray(region) * [width - 1, height - 1]).astype(np.int32)
            cv2.fillPoly(expected, [contour], 255)

        result = compose_regions(source, donor, np.eye(3), regions)
        changed = np.any(np.asarray(result) != np.asarray(source), axis=2)
        np.testing.assert_array_equal(changed, expected > 0)


if __name__ == "__main__":
    unittest.main()
