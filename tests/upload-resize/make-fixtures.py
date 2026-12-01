"""Fixtures for the upload-resize browser test: a phone-like photo with EXIF rotation and a small photo."""
import random, sys
from pathlib import Path
from PIL import Image, ImageDraw

out = Path(sys.argv[1]); out.mkdir(parents=True, exist_ok=True)
random.seed(1)
def photo(width, height):
    image = Image.new("RGB", (width, height))
    draw = ImageDraw.Draw(image)
    for _ in range(400):  # busy content so the JPEG is photo-sized
        x, y = random.randrange(width), random.randrange(height)
        draw.ellipse((x, y, x + random.randint(20, 400), y + random.randint(20, 400)), fill=tuple(random.randrange(256) for _ in range(3)))
    for y in range(0, height, 3):
        draw.line((0, y, width, y), fill=(y % 256, (y * 7) % 256, 90), width=1)
    return image
big = photo(4000, 3000)
ImageDraw.Draw(big).rectangle((0, 0, 400, 300), fill=(255, 0, 0))  # stored top-left marker
exif = Image.Exif(); exif[274] = 6  # displayed rotated 90° clockwise, like a portrait phone shot
big.save(out / "phone-portrait.jpg", quality=95, exif=exif.tobytes())
exif[274] = 3  # landscape shot held upside down
big.save(out / "phone-upside-down.jpg", quality=95, exif=exif.tobytes())
small_rotated = photo(1600, 1200)
ImageDraw.Draw(small_rotated).rectangle((0, 0, 160, 120), fill=(255, 0, 0))
exif[274] = 6
small_rotated.save(out / "small-rotated.jpg", quality=92, exif=exif.tobytes())
photo(1200, 800).save(out / "small-photo.jpg", quality=90)
photo(3000, 2000).save(out / "large-graphic.png")  # PNG graphics are never shrunk
for name in ("phone-portrait.jpg", "phone-upside-down.jpg", "small-rotated.jpg", "small-photo.jpg", "large-graphic.png"):
    print(name, (out / name).stat().st_size)
