# PRI Pantau Tumbuh — Python Imagery Pipeline

This directory contains the Python scripts invoked by Laravel queue jobs (`ProcessSentinelSceneJob`, `ProcessSentinelClipJob`, and `ProcessImageryJob`) to download Sentinel-2 data, calibrate and assemble 12-band multispectral rasters, and run TensorFlow/Keras PRI predictions.

## Prerequisites

-   Python **3.11+**
-   Virtual environment located at `scripts/venv` (recommended and ignored by `.gitignore`; `App\Services\PythonService` also checks `scripts/.venv`)
-   Trained model artifacts placed in `scripts/Data Model/` (gitignored):
    -   `Best_Model2.h5`
    -   `Best_Scaler2.pkl`

## Setup

```bash
cd scripts
python -m venv venv
```

Activate the virtual environment:

-   **Windows (PowerShell/CMD):**
    ```powershell
    .\venv\Scripts\activate
    ```
-   **macOS/Linux:**
    ```bash
    source venv/bin/activate
    ```

Install dependencies:

```bash
pip install -r requirements.txt
```

## Scripts Overview

| File | Purpose |
| ---- | ------- |
| `download_imagery.py` | Streams Sentinel-2 archives with resume support; attaches `Authorization: Bearer <COPERNICUS_DOWNLOAD_TOKEN>` when downloading from `download.dataspace.copernicus.eu`. |
| `process_to_multispectral_auto.py` | Extracts Sentinel-2 SAFE (L1C/L2A) bands into a 12-band 10 m GeoTIFF, embedding GDAL `scales`, `offsets`, `nodata=0`, `BAND_ORDER`, and `RADIOMETRY=SENTINEL_DN`. |
| `process_clipped_multispectral_auto.py` | Queries Sentinel Hub Catalog and Processing API for a GeoJSON polygon, mosaics tiles, masks to the polygon, and stores harmonized DN calibration metadata. |
| `sentinel_radiometry.py` | Shared calibration helper reading SAFE XML quantification/additive offsets and resolving DN-to-reflectance scaling for inference. |
| `process_imagery.py` | Runs tiled TensorFlow/Keras PRI inference on 12-band GeoTIFFs, converting Sentinel DN inputs to reflectance and masking nodata/DN=0 pixels to `NaN`. |
| `get_metadata_raster.py` | Inspects GeoTIFF/COG metadata, band details, wavelengths, and pixel statistics. |
| `process_to_true_color.py` | Generates true-color composites from Sentinel-2 imagery. |
| `tests/test_sentinel_radiometry.py` | Unit tests covering SAFE XML offset parsing and GeoTIFF radiometric calibration behavior. |

## Environment Variables Used by Pipeline Scripts

-   **`download_imagery.py`:** `COPERNICUS_DOWNLOAD_TOKEN` (passed automatically by `ProcessSentinelSceneJob` via `CopernicusTokenService::getDownloadAccessToken()`).
-   **`process_clipped_multispectral_auto.py`:** `SENTINELHUB_CLIENT_ID`, `SENTINELHUB_SECRET_ID`, `SENTINEL_CLIP_GEOJSON`, `SENTINEL_CLIP_DATE_FROM`, `SENTINEL_CLIP_DATE_TO`, `SENTINEL_CLIP_TILE_DIR`, `SENTINEL_CLIP_MERGED_PATH`, `SENTINEL_CLIP_OUTPUT`, plus optional `SENTINEL_CLIP_LIMIT`, `SENTINEL_CLIP_RESOLUTION`, `SENTINEL_CLIP_NODATA`, `SENTINEL_CLIP_SCENE_ID`.
-   **`process_imagery.py`:** `IMAGERY_INPUT_PATH`, `IMAGERY_OUTPUT_PATH`, `IMAGERY_MODEL_PATH`, `IMAGERY_SCALER_PATH`, `IMAGERY_SOURCE_TYPE`, optional `IMAGERY_TILE_SIZE` (default `2048`), and optional `IMAGERY_BATCH_SIZE` (default `1024`).

## Running Unit Tests

From the project root:

```powershell
# Windows
.\scripts\venv\Scripts\python.exe -m unittest discover -s scripts/tests
```

```bash
# macOS/Linux
./scripts/venv/bin/python -m unittest discover -s scripts/tests
```

## Troubleshooting

-   **`Python venv not found` in Laravel logs:** Ensure `scripts/venv` (or `scripts/.venv`) exists and contains `Scripts/python.exe` (Windows) or `bin/python` (Linux/macOS).
-   **`Model file not found` / `Scaler file not found`:** Place `Best_Model2.h5` and `Best_Scaler2.pkl` inside `scripts/Data Model/`.
-   **`Sentinel-2 DN calibration is missing`:** Reprocess the original SAFE archive with `process_to_multispectral_auto.py` or provide a calibrated GeoTIFF containing GDAL `scales`/`offsets` (or float reflectance).
