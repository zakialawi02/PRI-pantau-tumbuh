"""Sentinel-2 DN calibration for the multispectral and PRI processing scripts."""

import re
import xml.etree.ElementTree as ET
from pathlib import Path

import numpy as np


SPECTRAL_BANDS = (
    "B01", "B02", "B03", "B04", "B05", "B06", "B07", "B08", "B8A",
    "B09", "B10", "B11", "B12",
)
MODEL_BANDS = tuple(band for band in SPECTRAL_BANDS if band != "B10")


def read_safe_calibration(safe_dir: Path, level: str) -> tuple[float, dict[str, float]]:
    """Read the quantification and additive offset from the product XML."""
    if level not in {"L1C", "L2A"}:
        raise ValueError("Sentinel-2 product level is required for DN calibration.")

    metadata = ET.parse(safe_dir / f"MTD_MSI{level}.xml").getroot()
    elements = {element.tag.rsplit("}", 1)[-1]: element for element in metadata.iter()}
    quantification_tag = "BOA_QUANTIFICATION_VALUE" if level == "L2A" else "QUANTIFICATION_VALUE"
    offset_tag = "BOA_ADD_OFFSET" if level == "L2A" else "RADIO_ADD_OFFSET"
    quantification = float(elements[quantification_tag].text)
    if not np.isfinite(quantification) or quantification <= 0:
        raise ValueError("Invalid Sentinel-2 quantification value.")

    offsets = {
        SPECTRAL_BANDS[int(element.attrib["band_id"])]: float(element.text)
        for element in metadata.iter()
        if element.tag.rsplit("}", 1)[-1] == offset_tag
    }
    baseline = float(elements["PROCESSING_BASELINE"].text)
    if baseline >= 4 or offsets:
        if not all(band in offsets and np.isfinite(offsets[band]) for band in MODEL_BANDS):
            raise ValueError("Sentinel-2 metadata is missing a spectral band offset.")
    else:
        offsets = dict.fromkeys(MODEL_BANDS, 0.0)

    return quantification, offsets


def imagery_calibration(src, source_type: str = "") -> tuple[tuple[float, ...], tuple[float, ...]] | None:
    """Return per-band GDAL scales/offsets for DN inputs, or None for reflectance."""
    tags = src.tags()
    integer = all(np.issubdtype(np.dtype(dtype), np.integer) for dtype in src.dtypes)
    scales = tuple(src.scales)
    offsets = tuple(src.offsets)
    has_calibration = scales != (1.0,) * src.count or offsets != (0.0,) * src.count
    if tags.get("RADIOMETRY") == "SENTINEL_DN" and not has_calibration:
        raise ValueError("Sentinel-2 DN raster has no reflectance scale or offset.")
    if has_calibration:
        if not all(np.isfinite(value) and value > 0 for value in scales) or not all(np.isfinite(offsets)):
            raise ValueError("Invalid raster reflectance calibration.")
        return scales, offsets

    if not integer:
        return None

    # Older SAFE-derived files did not persist calibration in the GeoTIFF.
    baseline = re.search(r"S2[ABC]_MSIL[12][CA]_.*?_N(\d{4})(?:_|\b)", Path(src.name).name, re.I)
    if baseline:
        additive_offset = -0.1 if int(baseline.group(1)) >= 400 else 0.0
        return (0.0001,) * src.count, (additive_offset,) * src.count

    # Sentinel Hub output was harmonized before being written as integer DN.
    if tags.get("SCENE_ID") and tags.get("ACQUISITION_TIME") and tags.get("PLATFORM"):
        return (0.0001,) * src.count, (0.0,) * src.count

    if source_type == "sentinel-2" or tags.get("BAND_ORDER") == ",".join(MODEL_BANDS):
        raise ValueError("Sentinel-2 DN calibration is missing. Reprocess the SAFE product or provide a calibrated GeoTIFF.")
    return None
