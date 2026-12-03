"""Read the display geometry of private provider outputs with embedded EXIF orientation."""
import json
import sys

from PIL import Image


if __name__ == "__main__":
    with Image.open(sys.argv[1]) as photo:
        if photo.width * photo.height > 100_000_000:
            raise ValueError("Source image exceeds the supported dimensions.")
        size = photo.size
        if photo.getexif().get(274, 1) in (5, 6, 7, 8):
            size = size[::-1]
        print(json.dumps(size))
