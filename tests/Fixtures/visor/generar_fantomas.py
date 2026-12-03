"""Genera DICOM sintéticos (fantomas, datos ficticios) sin dependencias para probar el visor: TC volumétrica de
tórax con nódulo, TC previa del mismo paciente, mastografía de 4 proyecciones y ecografía multicuadro. Explicit VR
Little Endian. Uso: python3 -I generar_fantomas.py <carpeta> [raíz UID]; deja un ZIP por estudio para cargarlo a un estudio
de la app (StudyImage) o a un PACS de pruebas. Ver la nota de diseño interna."""
import struct, os, math, sys, zipfile, random
OUT = sys.argv[1]
# Raíz de UID de prueba; un segundo argumento la cambia (para subir otra copia sin chocar con la primera).
ROOT = sys.argv[2] if len(sys.argv) > 2 else "1.2.826.0.1.3680043.10.1999"
_c = [0]
def uid(*p):
    _c[0] += 1
    return ".".join([ROOT] + [str(x) for x in p] + [str(_c[0])])

LONG_VR = {"OB", "OW", "OF", "SQ", "UT", "UN", "UC", "UR", "OD", "OL", "OV"}
def elem(g, e, vr, val):
    if isinstance(val, str):
        b = val.encode("latin-1")
        if len(b) % 2:
            b += b"\0" if vr == "UI" else b" "
    elif vr == "US":
        b = b"".join(struct.pack("<H", v) for v in (val if isinstance(val, list) else [val]))
    elif vr == "UL":
        b = struct.pack("<I", val)
    else:
        b = val
    hdr = struct.pack("<HH", g, e) + vr.encode()
    if vr in LONG_VR:
        hdr += b"\0\0" + struct.pack("<I", len(b))
    else:
        hdr += struct.pack("<H", len(b))
    return hdr + b

def write(path, sop_class, sop_uid, tags, pixel):
    meta = b"".join([
        elem(2, 1, "OB", b"\0\1"), elem(2, 2, "UI", sop_class), elem(2, 3, "UI", sop_uid),
        elem(2, 0x10, "UI", "1.2.840.10008.1.2.1"), elem(2, 0x12, "UI", ROOT + ".1"),
    ])
    meta = elem(2, 0, "UL", len(meta)) + meta
    body = []
    for (g, e, vr, v) in sorted(tags + [(8, 0x16, "UI", sop_class), (8, 0x18, "UI", sop_uid)]):
        body.append(elem(g, e, vr, v))
    body.append(elem(0x7FE0, 0x10, "OW", pixel))
    with open(path, "wb") as f:
        f.write(b"\0" * 128 + b"DICM" + meta + b"".join(body))

def common(patient, study, series, modality, date, desc, sdesc, body, snum):
    name, pid, dob, sex = patient
    return [
        (8, 0x20, "DA", date), (8, 0x30, "TM", "101500"), (8, 0x50, "SH", study["acc"]), (8, 0x60, "CS", modality),
        (8, 0x70, "LO", "FANTOMA SINTETICO"), (8, 0x1030, "LO", desc), (8, 0x103E, "LO", sdesc),
        (8, 0x21, "DA", date), (8, 0x5, "CS", "ISO_IR 100"),
        (0x10, 0x10, "PN", name), (0x10, 0x20, "LO", pid), (0x10, 0x30, "DA", dob), (0x10, 0x40, "CS", sex),
        (0x18, 0x15, "CS", body),
        (0x20, 0xD, "UI", study["uid"]), (0x20, 0xE, "UI", series), (0x20, 0x10, "SH", "1"), (0x20, 0x11, "IS", str(snum)),
    ]

def ct_study(patient, date, acc, desc, nz=96, n=256, shift=0.0, outdir=None):
    study = {"uid": uid(1), "acc": acc}
    series = uid(2); frame = uid(3)
    dx = 1.2; dz = 1.5
    files = []
    for k in range(nz):
        z = -nz * dz / 2 + k * dz
        px = bytearray()
        for j in range(n):
            y = (j - n / 2) * dx
            for i in range(n):
                x = (i - n / 2) * dx
                hu = -1000
                if (x / 140) ** 2 + (y / 100) ** 2 <= 1:
                    hu = 40  # tejido blando
                    if ((x + 55) / 45) ** 2 + (y / 60) ** 2 <= 1 or ((x - 55) / 45) ** 2 + (y / 60) ** 2 <= 1:
                        hu = -820  # pulmones
                    if (x ** 2 + (y - 75) ** 2) <= 14 ** 2:
                        hu = 700  # columna
                    if ((x - 50 - shift) ** 2 + (y + 10) ** 2 + (z - 10) ** 2) <= (18 + shift) ** 2:
                        hu = 60  # nódulo (crece en el estudio actual)
                    if ((x + 10) ** 2 + (y + 40) ** 2) <= 20 ** 2:
                        hu = 250  # aorta con contraste
                px += struct.pack("<H", hu + 1024)
        tags = common(patient, study, series, "CT", date, desc, "TORAX 1.5 mm", "CHEST", 2) + [
            (0x18, 0x50, "DS", "1.5"), (0x18, 0x88, "DS", "1.5"),
            (0x20, 0x13, "IS", str(k + 1)), (0x20, 0x32, "DS", f"{-n/2*dx:.1f}\\{-n/2*dx:.1f}\\{z:.2f}"),
            (0x20, 0x37, "DS", "1\\0\\0\\0\\1\\0"), (0x20, 0x52, "UI", frame), (0x20, 0x1041, "DS", f"{z:.2f}"),
            (0x28, 0x2, "US", 1), (0x28, 0x4, "CS", "MONOCHROME2"), (0x28, 0x10, "US", n), (0x28, 0x11, "US", n),
            (0x28, 0x30, "DS", f"{dx}\\{dx}"), (0x28, 0x100, "US", 16), (0x28, 0x101, "US", 12), (0x28, 0x102, "US", 11),
            (0x28, 0x103, "US", 0), (0x28, 0x1050, "DS", "40"), (0x28, 0x1051, "DS", "400"),
            (0x28, 0x1052, "DS", "-1024"), (0x28, 0x1053, "DS", "1"),
        ]
        p = os.path.join(outdir, f"ct_{k:03d}.dcm")
        write(p, "1.2.840.10008.5.1.4.1.1.2", uid(4), tags, bytes(px))
        files.append(p)
    return study, files

def mg_study(patient, date, acc, outdir):
    study = {"uid": uid(1), "acc": acc}
    files = []
    views = [("R", "CC"), ("L", "CC"), ("R", "MLO"), ("L", "MLO")]
    n = 256
    for idx, (lat, view) in enumerate(views):
        series = uid(2)
        px = bytearray()
        for j in range(n):
            for i in range(n):
                xx = i if lat == "L" else n - 1 - i
                inside = ((xx) / 200) ** 2 + ((j - n / 2) / 120) ** 2 <= 1
                v = 2600 if inside else 200
                if inside and ((xx - 90) ** 2 + (j - 110 - idx * 5) ** 2) < 64:
                    v = 3600
                px += struct.pack("<H", v)
        tags = common(patient, study, series, "MG", date, "MASTOGRAFIA BILATERAL", f"{lat} {view}", "BREAST", idx + 1) + [
            (0x18, 0x5101, "CS", view), (0x20, 0x62, "CS", lat), (0x20, 0x13, "IS", "1"),
            (0x20, 0x20, "CS", "A\\R" if lat == "L" else "P\\L"),
            (0x28, 0x2, "US", 1), (0x28, 0x4, "CS", "MONOCHROME2"), (0x28, 0x10, "US", n), (0x28, 0x11, "US", n),
            (0x28, 0x30, "DS", "0.1\\0.1"), (0x28, 0x100, "US", 16), (0x28, 0x101, "US", 12), (0x28, 0x102, "US", 11),
            (0x28, 0x103, "US", 0), (0x28, 0x1050, "DS", "2000"), (0x28, 0x1051, "DS", "4000"),
        ]
        p = os.path.join(outdir, f"mg_{idx}.dcm")
        write(p, "1.2.840.10008.5.1.4.1.1.1.2", uid(4), tags, bytes(px))
        files.append(p)
    return study, files

def us_cine(patient, date, acc, outdir, frames=40, n=160):
    study = {"uid": uid(1), "acc": acc}
    series = uid(2)
    px = bytearray()
    for f in range(frames):
        r = 30 + 12 * math.sin(2 * math.pi * f / frames)
        for j in range(n):
            for i in range(n):
                d = math.hypot(i - n / 2, j - n / 2)
                px.append(220 if abs(d - r) < 3 else (40 + (i * j + f * 7) % 30))
    tags = common(patient, study, series, "US", date, "ECOCARDIOGRAMA", "CINE 4 CAMARAS", "HEART", 1) + [
        (0x18, 0x1063, "DS", "40"), (0x18, 0x40, "IS", "25"), (0x20, 0x13, "IS", "1"),
        (0x28, 0x2, "US", 1), (0x28, 0x4, "CS", "MONOCHROME2"), (0x28, 0x8, "IS", str(frames)),
        (0x28, 0x9, "AT", struct.pack("<HH", 0x18, 0x1063)),
        (0x28, 0x10, "US", n), (0x28, 0x11, "US", n), (0x28, 0x100, "US", 8), (0x28, 0x101, "US", 8),
        (0x28, 0x102, "US", 7), (0x28, 0x103, "US", 0),
    ]
    p = os.path.join(outdir, "us_cine.dcm")
    write(p, "1.2.840.10008.5.1.4.1.1.3.1", uid(4), tags, bytes(px))
    return study, [p]

def zipit(name, files):
    zp = os.path.join(OUT, name)
    with zipfile.ZipFile(zp, "w", zipfile.ZIP_DEFLATED) as z:
        for f in files:
            z.write(f, os.path.basename(f))
    return zp

patient = ("PRUEBA^FANTOMA^UNO", "FANT-0001", "19700101", "O")
res = {}
for key, fn in [
    ("ct_actual", lambda d: ct_study(patient, "20261101", "ACC-CT-2", "TC DE TORAX SIMPLE", shift=4.0, outdir=d)),
    ("ct_previa", lambda d: ct_study(patient, "20251101", "ACC-CT-1", "TC DE TORAX SIMPLE", nz=64, shift=0.0, outdir=d)),
    ("mg", lambda d: mg_study(patient, "20261102", "ACC-MG-1", d)),
    ("us", lambda d: us_cine(patient, "20261103", "ACC-US-1", d)),
]:
    d = os.path.join(OUT, key); os.makedirs(d, exist_ok=True)
    study, files = fn(d)
    res[key] = (study["uid"], zipit(key + ".zip", files), len(files))
for k, v in res.items():
    print(k, *v)
