"""Вход для выделенного SSH-ключа, Python запускается с -IB."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from worker import dump, main

if __name__ == "__main__":
    print(dump(main()))
