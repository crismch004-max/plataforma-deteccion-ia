from pathlib import Path
from PIL import Image

RAIZ = Path(__file__).resolve().parent.parent / "public" / "items"
DESTINO = RAIZ / "thumbs"
EXTENSIONES = {".jpg", ".jpeg", ".png", ".webp"}

DESTINO.mkdir(exist_ok=True)
for origen in sorted((RAIZ / "imagenes").iterdir()):
    if origen.suffix.lower() not in EXTENSIONES:
        continue
    salida = DESTINO / (origen.stem + ".jpg")
    if salida.exists() and salida.stat().st_mtime >= origen.stat().st_mtime:
        continue
    with Image.open(origen) as imagen:
        imagen = imagen.convert("RGB")
        imagen.thumbnail((720, 720))
        imagen.save(salida, "JPEG", quality=82, optimize=True, progressive=True)
    print(salida.name)
