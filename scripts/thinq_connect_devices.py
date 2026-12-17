#!/usr/bin/env python3
"""Список устройств через официальный SDK LG ThinQ Connect (pip install thinqconnect).

Запуск (окружение pyenv `thinq-connect`, токен - в переменной окружения, не в аргументах: аргументы видны в ps):

    THINQ_PAT=<токен> pyenv exec python scripts/thinq_connect_devices.py --country RU
    THINQ_PAT=<токен> pyenv exec python scripts/thinq_connect_devices.py --country RU --json
    THINQ_PAT=<токен> pyenv exec python scripts/thinq_connect_devices.py --country RU --profile   # профиль каждого устройства

Токен выдаёт https://connect-pat.lgthinq.com. client_id по правилам SDK должен быть уникальным для каждого клиента,
поэтому один раз генерируется (uuid4) и сохраняется в ~/.thinq_connect/client_id (или --client-id / THINQ_CLIENT_ID).

Коды выхода: 0 - успех (в том числе пустой список); 1 - ошибка API; 64 - неверные параметры.
"""
import argparse
import asyncio
import json
import os
import sys
import uuid
from pathlib import Path

from aiohttp import ClientError, ClientSession
from thinqconnect import ThinQAPIException
from thinqconnect.thinq_api import ThinQApi

STATE_DIR = Path.home() / ".thinq_connect"


def load_client_id(explicit):
    """client_id: аргумент, переменная окружения или сохранённый uuid4 (создаётся при первом запуске)."""
    if explicit:
        return explicit
    if os.environ.get("THINQ_CLIENT_ID"):
        return os.environ["THINQ_CLIENT_ID"]
    path = STATE_DIR / "client_id"
    if path.exists():
        return path.read_text().strip()
    STATE_DIR.mkdir(mode=0o700, exist_ok=True)
    client_id = str(uuid.uuid4())
    path.write_text(client_id)
    path.chmod(0o600)
    return client_id


def devices_table(devices):
    """Таблица для консоли: deviceId, тип, модель, имя."""
    rows = [("deviceId", "deviceType", "modelName", "alias")]
    for device in devices:
        info = device.get("deviceInfo") or {}
        rows.append((device.get("deviceId", "?"), info.get("deviceType", "?"), info.get("modelName", "?"), info.get("alias", "")))
    widths = [max(len(str(row[i])) for row in rows) for i in range(4)]
    return "\n".join("  ".join(str(cell).ljust(widths[i]) for i, cell in enumerate(row)).rstrip() for row in rows)


async def fetch(args, pat):
    """Список устройств (и профили, если нужно). Возвращает (устройства, профили)."""
    async with ClientSession() as session:
        api = ThinQApi(session=session, access_token=pat, country_code=args.country, client_id=load_client_id(args.client_id))
        devices = await api.async_get_device_list() or []
        profiles = {}
        if args.profile:
            for device in devices:
                profiles[device["deviceId"]] = await api.async_get_device_profile(device["deviceId"])
        return devices, profiles


def main(argv=None):
    parser = argparse.ArgumentParser(description="Список устройств LG ThinQ Connect по личному токену (PAT)")
    parser.add_argument("--country", default=os.environ.get("THINQ_COUNTRY", ""), help="код страны ISO 3166-1 alpha-2, например RU")
    parser.add_argument("--client-id", default=None, help="идентификатор клиента (по умолчанию сохранённый uuid4)")
    parser.add_argument("--pat-file", default=None, help="файл с токеном (иначе переменная окружения THINQ_PAT)")
    parser.add_argument("--json", action="store_true", help="вывести ответ API как JSON")
    parser.add_argument("--profile", action="store_true", help="дополнительно получить профиль каждого устройства")
    args = parser.parse_args(argv)

    args.country = args.country.upper()
    if len(args.country) != 2 or not args.country.isalpha():
        print("укажите код страны: --country RU", file=sys.stderr)
        return 64
    pat = Path(args.pat_file).read_text().strip() if args.pat_file else os.environ.get("THINQ_PAT", "").strip()
    if not pat:
        print("нет токена: переменная окружения THINQ_PAT или --pat-file (токен выдаёт https://connect-pat.lgthinq.com)", file=sys.stderr)
        return 64

    try:
        devices, profiles = asyncio.run(fetch(args, pat))
    except ThinQAPIException as error:
        print(f"ошибка API: {error}", file=sys.stderr)
        return 1
    except (ClientError, asyncio.TimeoutError, OSError) as error:
        print(f"запрос не выполнен: {error}", file=sys.stderr)
        return 1

    if args.json:
        print(json.dumps({"devices": devices, "profiles": profiles} if args.profile else devices, ensure_ascii=False, indent=2))
    else:
        print(devices_table(devices))
        if not devices:
            print("\nустройств в аккаунте нет (или Connect API их не видит: старые модели на прежней платформе ThinQ часто не попадают в список)", file=sys.stderr)
        for device_id, profile in profiles.items():
            print(f"\nпрофиль {device_id}:\n{json.dumps(profile, ensure_ascii=False, indent=2)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
