import hashlib
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import _captura
from apoyo import TOKEN

SECRETO = TOKEN.split("|", 1)[1]
HUELLA = hashlib.sha256(TOKEN.encode("utf-8")).hexdigest()


class PruebasPrivacidadGlobal(unittest.TestCase):
    def test_ningun_token_secreto_ni_hash_aparece_en_stdout_ni_stderr(self):
        salida = _captura.texto_stdout() + "\n" + _captura.texto_stderr()
        for prohibido in _captura.secretos():
            self.assertNotIn(prohibido, salida)
        self.assertNotIn(TOKEN, salida)
        self.assertNotIn(SECRETO, salida)
        self.assertNotIn(HUELLA, salida)


if __name__ == "__main__":
    unittest.main()
