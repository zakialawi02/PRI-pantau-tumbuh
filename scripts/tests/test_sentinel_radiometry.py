import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from sentinel_radiometry import MODEL_BANDS, imagery_calibration, read_safe_calibration


class SentinelRadiometryTest(unittest.TestCase):
    def test_l2a_metadata_uses_band_ids_including_b8a_and_b10(self):
        with tempfile.TemporaryDirectory() as directory:
            metadata = Path(directory) / "MTD_MSIL2A.xml"
            offsets = "".join(
                f'<BOA_ADD_OFFSET band_id="{index}">{-1000-index}</BOA_ADD_OFFSET>'
                for index in range(13)
            )
            metadata.write_text(
                '<root xmlns="urn:test"><PROCESSING_BASELINE>05.13</PROCESSING_BASELINE>'
                '<BOA_QUANTIFICATION_VALUE>10000</BOA_QUANTIFICATION_VALUE>'
                f'{offsets}</root>',
                encoding="utf-8",
            )
            quantification, offsets_by_band = read_safe_calibration(Path(directory), "L2A")

        self.assertEqual(quantification, 10000)
        self.assertEqual(offsets_by_band["B8A"], -1008)
        self.assertEqual(offsets_by_band["B11"], -1011)
        self.assertNotIn("B10", MODEL_BANDS)

    def test_legacy_product_without_offset_uses_zero(self):
        with tempfile.TemporaryDirectory() as directory:
            metadata = Path(directory) / "MTD_MSIL1C.xml"
            metadata.write_text(
                '<root><PROCESSING_BASELINE>03.00</PROCESSING_BASELINE>'
                '<QUANTIFICATION_VALUE>10000</QUANTIFICATION_VALUE></root>',
                encoding="utf-8",
            )
            _, offsets = read_safe_calibration(Path(directory), "L1C")

        self.assertEqual(offsets, dict.fromkeys(MODEL_BANDS, 0.0))

    def test_tagged_raster_calibration_is_used_as_stored(self):
        source = self.source(tags={"RADIOMETRY": "SENTINEL_DN"})
        source.scales = (0.0001,) * 12
        source.offsets = (-0.1,) * 12
        scales, offsets = imagery_calibration(source, "sentinel-2")

        self.assertAlmostEqual(2000 * scales[0] + offsets[0], 0.1)

    def test_preexisting_safe_image_can_use_its_product_baseline(self):
        source = self.source(name="S2A_MSIL2A_20261207T023121_N0513_R046_T50MKD_multispectral.tif")
        scales, offsets = imagery_calibration(source, "sentinel-2")

        self.assertEqual(scales, (0.0001,) * 12)
        self.assertEqual(offsets, (-0.1,) * 12)

    def test_clipped_harmonized_dn_does_not_get_safe_offset(self):
        source = self.source(tags={"SCENE_ID": "id", "ACQUISITION_TIME": "date", "PLATFORM": "sentinel-2"})
        self.assertEqual(imagery_calibration(source, "sentinel-2"), ((0.0001,) * 12, (0.0,) * 12))

    def test_float_reflectance_does_not_get_scaled_twice(self):
        self.assertIsNone(imagery_calibration(self.source(dtype="float32"), "sentinel-2"))

    def test_ambiguous_dn_is_rejected(self):
        with self.assertRaises(ValueError):
            imagery_calibration(self.source(), "sentinel-2")

    def source(self, name="example.tif", dtype="uint16", tags=None):
        source = Mock()
        source.name = name
        source.count = 12
        source.dtypes = (dtype,) * 12
        source.scales = (1.0,) * 12
        source.offsets = (0.0,) * 12
        source.tags.return_value = tags or {}
        return source


if __name__ == "__main__":
    unittest.main()
