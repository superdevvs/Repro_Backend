import sys
import unittest
import tempfile
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, PngImagePlugin

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "resources" / "lightbox-ai"))
from composite import Hold, compose_declutter, compose_regions, lawn_selection, read_sky_matte, registration, sky_selection
from sky_matte import SKY_MATTE_VERSION, native_matte


class LightboxRegionBoundariesTest(unittest.TestCase):
    def test_declutter_small_objects_keep_no_color_ghosts_beside_a_large_removal(self):
        w, h = 1200, 400
        guide = np.full((h, w, 3), 160, np.uint8)
        source = guide.copy()
        source[162:219, 500:508] = [48, 25, 220]
        source[100:285, 680:885] = [70, 40, 50]
        def rectangle(left, top, right, bottom):
            return [[x/(w-1), y/(h-1)] for x, y in [(left, top),(right, top),(right,bottom),(left,bottom)]]
        regions = [rectangle(499, 161, 509, 220), rectangle(660, 80, 905, 305)]
        result = np.asarray(compose_declutter(Image.fromarray(source), Image.fromarray(guide), np.eye(3), regions))
        np.testing.assert_array_equal(result, guide)

    def test_declutter_removes_reflected_light_without_copying_unmarked_fixture_or_donor_grout(self):
        # Pink fabric colors nearby white tiles. Unmarked grout is sharper in the original.
        height, width = 320, 512
        base = np.full((height, width, 3), 170, np.float32)
        base[::12] -= 25
        y, x = np.mgrid[:height, :width]
        falloff = np.exp(-((x-225)/60)**2 - ((y-165)/90)**2)[..., None]
        source = np.uint8(np.rint(base + falloff * [16, -12, -8]))
        source[65:251, 193:238] = [180, 68, 106]
        guide = np.uint8(base)
        guide[145:150, 275:315] = 30  # Invented rail outside the selection.
        guide[60:130, 445:495] = 20
        regions = [[[.35, .15], [.49, .15], [.49, .85], [.35, .85]]]
        rendered = np.asarray(compose_declutter(Image.fromarray(source), Image.fromarray(guide), np.eye(3), regions))
        np.testing.assert_array_equal(rendered[167, 205], [170, 170, 170])
        self.assertLess(abs(int(rendered[166, 255, 0]) - int(rendered[166, 255, 1])), 6)
        self.assertGreater(int(source[166, 255, 0]) - int(source[166, 255, 1]), 18)
        self.assertGreater(int(rendered[145, 295, 0]), 150)
        self.assertGreater(int(rendered[145, 285, 0]) - int(rendered[144, 285, 0]), 20)
        np.testing.assert_array_equal(rendered[:, 420:], source[:, 420:])
        for left in (179, 250):
            strip = rendered[165, left-4:left+5].astype(float)
            self.assertLess(np.abs(np.diff(strip, axis=0)).max(), 3, 'No polygon seam on a flat tile.')

    def test_declutter_normalizes_global_color_drift_without_relighting_the_room(self):
        source = np.full((180, 280, 3), (140, 160, 170), np.uint8)
        guide = np.full_like(source, (160, 185, 202))
        source[65:115, 110:160] = [198, 75, 98]
        regions = [[[.34, .29], [.63, .29], [.63, .70], [.34, .70]]]
        result = np.asarray(compose_declutter(Image.fromarray(source), Image.fromarray(guide), np.eye(3), regions))
        np.testing.assert_array_equal(result, np.broadcast_to([140, 160, 170], result.shape))

    def test_declutter_allows_only_a_narrow_missing_strip_at_the_frame(self):
        surface = np.full((220, 600, 3), (130, 155, 160), np.uint8)
        photo = surface.copy()
        photo[90:146, :20] = [110, 67, 65]
        source, guide = Image.fromarray(photo), Image.fromarray(surface)
        regions = [[[0, .35], [.05, .35], [.05, .72], [0, .72]]]
        transform = np.eye(3)
        transform[0, 2] = 2
        changed = np.asarray(compose_declutter(source, guide, transform, regions))
        np.testing.assert_array_equal(changed[110, 0], surface[110, 0])
        transform[0, 2] = 14
        with self.assertRaises(Hold):
            compose_declutter(source, guide, transform, regions)

    def test_native_sky_touching_frame_edge_uses_pixel_centers_for_a_smaller_donor(self):
        # Upsampling a matched pair should retain the strip at the last source pixel.
        rng = np.random.default_rng(632)
        pixels = rng.integers(0, 256, (180, 250, 3), dtype=np.uint8)
        donor = Image.fromarray(pixels)
        source = donor.resize((1000, 720), Image.Resampling.BICUBIC)
        mask = Image.new("L", source.size)
        mask.paste(255, (0, 0, source.width, 160))
        matrix = registration(source, donor, [], mask, pixel_centers=True)
        rendered = compose_regions(source, donor, matrix, [], mask, soft=True)
        self.assertEqual(rendered.size, source.size)
        self.assertEqual(rendered.getpixel((25, 500)), source.getpixel((25, 500)))
        # A visibly cropped donor still fails the bounds test.
        matrix[0, 2] -= 40
        with self.assertRaises(Hold):
            compose_regions(source, donor, matrix, [], mask, soft=True)

    def test_soft_sky_and_manual_union_keep_fractional_alpha_and_protected_pixels(self):
        coverage = np.zeros((100, 200), np.uint8)
        coverage[10:65, 20:80] = 64
        coverage[30:40, 35:45] = 0
        original = Image.new("RGB", (200, 100))
        donor = Image.new("RGB", original.size, (255, 255, 255))
        manual = [[[.25, .2], [.7, .2], [.7, .55], [.25, .55]]]
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / "selection.png"
            meta = PngImagePlugin.PngInfo()
            meta.add_text("lightbox_sky_matte", SKY_MATTE_VERSION)
            Image.fromarray(coverage).save(path, pnginfo=meta)
            mask = read_sky_matte(path, original.size)
            self.assertIsNotNone(mask)
            with self.assertRaises(Hold):
                read_sky_matte(path, (100, 200))
            Image.fromarray(coverage).save(path)
            self.assertIsNone(read_sky_matte(path, original.size))
        combined = sky_selection(original, mask, manual)
        output = np.asarray(compose_regions(original, donor, np.eye(3), manual, combined, soft=True))
        np.testing.assert_array_equal(output[:, :, 0], np.asarray(combined))
        for point, expected in [((15, 30), 64), ((33, 37), 0), ((33, 60), 255), ((33, 98), 255)]:
            self.assertEqual(int(output[point][0]), expected)

    def test_native_resolution_refines_edges_and_keeps_unselected_interiors_black(self):
        # A hard tree branch through partially selected sky straddles a processing tile boundary.
        photo = np.full((240, 1536, 3), (155, 199, 232), np.uint8)
        photo[:, 764:770] = (31, 24, 17)
        low = np.zeros((60, 384), np.uint8)
        low[:, :300] = 220
        low[:, 191:193] = 75
        source, mask = Image.fromarray(photo), Image.fromarray(low)
        guided = np.asarray(native_matte(source, mask))
        bilinear = np.asarray(mask.resize(source.size, Image.Resampling.BILINEAR))
        self.assertEqual(guided.shape, (240, 1536))
        self.assertLess(guided[122, 764], bilinear[122, 764])
        self.assertGreater(guided[122, 770], bilinear[122, 770])
        self.assertLess(abs(int(guided[122, 767]) - int(guided[122, 768])), 8)
        self.assertTrue(np.all(guided[:, 1240:] == 0))
        self.assertTrue(np.all(guided[0] == guided[122]))

    def test_sky_mask_preserves_tree_cutouts_and_unions_overlapping_manual_regions_once(self):
        source = Image.new("RGB", (200, 160), (33, 80, 40))
        guide = Image.new("RGB", source.size, (92, 180, 250))
        original = np.zeros((80, 100), np.uint8)
        original[:35, :] = 255
        original[4:29, 36:43] = 0
        regions = [[[.05, .32], [.38, .32], [.38, .6], [.05, .6]],
                   [[.25, .46], [.56, .46], [.56, .68], [.25, .68]]]
        with tempfile.TemporaryDirectory() as scratch:
            file = Path(scratch) / "selection.png"
            Image.fromarray(original).save(file)
            mask = lawn_selection(source.size, regions, file)
        result = np.asarray(compose_regions(source, guide, np.eye(3), regions, mask))
        np.testing.assert_array_equal(result[20, 78], (33, 80, 40))
        np.testing.assert_array_equal(result[20, 60], (92, 180, 250))
        np.testing.assert_array_equal(result[82, 62], (92, 180, 250))
        np.testing.assert_array_equal(np.any(result != np.asarray(source), axis=2), np.asarray(mask) > 0)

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
