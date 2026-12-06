"""Private-source image intake; never writes source images to the repository."""
import collections
import io
import zipfile
from pathlib import PurePosixPath
from bs4 import BeautifulSoup
from PIL import Image

def inspect(html, archive):
    soup = BeautifulSoup(html, "html.parser")
    with zipfile.ZipFile(archive) as z:
        index = collections.defaultdict(list)
        for item in z.infolist():
            p = PurePosixPath(item.filename)
            if item.is_dir() or "__MACOSX" in p.parts or p.name.startswith("._"):
                continue
            index[p.name].append(item)
        result = []
        heading = ""
        for tag in soup.find_all(["h2", "h3", "h4", "img"]):
            if tag.name != "img":
                heading = tag.get_text(strip=True)
                continue
            if tag.get("data-modal") != "true":
                continue
            name = PurePosixPath(tag.get("src", "")).name
            matches = index.get(name, [])
            row = dict(name=name, heading=heading, status="missing")
            if len(matches) > 1:
                row["status"] = "ambiguous"
            elif len(matches) == 1:
                try:
                    if matches[0].file_size > 20_000_000:
                        raise ValueError("image too large")
                    with Image.open(io.BytesIO(z.read(matches[0]))) as im:
                        row["width"], row["height"] = im.size
                        im.verify()
                    row["status"] = "verified"
                except Exception:
                    row["status"] = "invalid_image"
            result.append(row)
        return result
