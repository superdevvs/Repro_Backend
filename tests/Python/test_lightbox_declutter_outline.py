from pathlib import Path
import sys
import unittest

import cv2
import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "resources" / "lightbox-ai"))
from declutter_outline import trace


class DeclutterOutlineTest(unittest.TestCase):
    def test_fabric_follows_its_sloping_edges_and_preserves_the_tile_above_and_below(self):
        photo = np.full((800, 600, 3), [169, 174, 174], np.uint8)
        photo[::40] -= 14
        cv2.fillPoly(photo, [np.array([[210, 78], [272, 148], [268, 562], [210, 681]])], (126, 113, 184))
        outline = trace(photo, [94, 345, 855, 458])
        self.assertIsNotNone(outline)
        polygon = np.array([[x*.6, y*.8] for y,x in outline], np.float32)
        self.assertGreaterEqual(cv2.pointPolygonTest(polygon, (235, 300), False), 0)
        self.assertLess(cv2.pointPolygonTest(polygon, (267, 95), False), 0)
        self.assertLess(cv2.pointPolygonTest(polygon, (260, 665), False), 0)

    def test_solid_background_provides_no_refined_outline(self):
        self.assertIsNone(trace(np.full((200, 320, 3), 139, np.uint8), [200, 300, 700, 650]))
