import hashlib
import sys
import threading

_lock = threading.Lock()
_out = []
_err = []
_secretos: set[str] = set()


class _Tee:
    def __init__(self, original, partes):
        self._original = original
        self._partes = partes

    def write(self, texto):
        with _lock:
            self._partes.append(texto)
        return self._original.write(texto)

    def flush(self):
        return self._original.flush()

    def __getattr__(self, nombre):
        return getattr(self._original, nombre)


_stdout_original = sys.stdout
_stderr_original = sys.stderr
sys.stdout = _Tee(_stdout_original, _out)
sys.stderr = _Tee(_stderr_original, _err)


def registrar_secreto(valor: str) -> None:
    if valor:
        with _lock:
            _secretos.add(valor)


def registrar_token(token: str) -> None:
    registrar_secreto(token)
    if "|" in token:
        secreto = token.split("|", 1)[1]
        if len(secreto) >= 12:
            registrar_secreto(secreto)
    registrar_secreto(hashlib.sha256(token.encode("utf-8")).hexdigest())


def secretos() -> list[str]:
    with _lock:
        return list(_secretos)


def texto_stdout() -> str:
    with _lock:
        return "".join(_out)


def texto_stderr() -> str:
    with _lock:
        return "".join(_err)


def marca_stdout() -> int:
    with _lock:
        return len(_out)


def stdout_desde(marca: int) -> str:
    with _lock:
        return "".join(_out[marca:])


def marca_stderr() -> int:
    with _lock:
        return len(_err)


def stderr_desde(marca: int) -> str:
    with _lock:
        return "".join(_err[marca:])
