"""Fallback de tokenizer para o fish-speech (s1-mini) — mantido pelo
fishDub. O main do upstream não carrega checkpoints com layout
tokenizer.tiktoken (issue #1266); este arquivo é injetado pelo
setup_engines.py dentro de fish_speech/tokenizer.py no pós-clone.
"""

class _FishTiktokenFallback:
    """FISHDUB_TIKTOKEN_FALLBACK — o checkpoint s1-mini só embarca
    tokenizer.tiktoken (+special_tokens.json), layout que o AutoTokenizer não
    resolve (o config.json tem model_type `dual_ar`, não registrado no
    transformers — upstream issue #1266, s1-mini quebrado no main). Réplica
    do carregamento direto do v1.5.1 expondo a interface HF usada acima.
    """

    TIKTOKEN_MAX_ENCODE_CHARS = 400_000

    # Padrão exato do v1.5.1 (inclui o quirk `\?!\S` literal do original)
    FISH_TIKTOKEN_PATTERN = "|".join(
        [
            r"(?i:'s|'t|'re|'ve|'m|'ll|'d)",
            r"\p{P}",
            r"[^\r\n\p{L}\p{N}]?\p{L}+",
            r"\p{N}",
            r" ?[^\s\p{L}\p{N}]+[\r\n]*",
            r"\s*[\r\n]+",
            r"\s+(\?!\S)",
            r"\s+",
        ]
    )

    def __init__(self, model_path: str):
        import base64
        import json as _json

        import tiktoken

        path = Path(model_path)
        bpe_file = path if path.is_file() else path / "tokenizer.tiktoken"
        self._ranks: dict[bytes, int] = {}
        for raw_line in bpe_file.read_bytes().splitlines():
            if not raw_line:
                continue
            token, rank = raw_line.split()
            self._ranks[base64.b64decode(token)] = int(rank)

        # Fonte autoritativa dos IDs especiais: special_tokens.json do
        # checkpoint (IDs exatos do treino — a enumeração abaixo é só o
        # último recurso para checkpoints sem o JSON)
        specials_path = bpe_file.parent / "special_tokens.json"
        if specials_path.is_file():
            self.all_special_tokens_with_ids = dict(_json.loads(specials_path.read_text()))
        else:
            special_token_begin = len(self._ranks)
            self.all_special_tokens_with_ids = {
                token: special_token_begin + i for i, token in enumerate(ALL_SPECIAL_TOKENS)
            }

        self._tkt = tiktoken.core.Encoding(
            name=bpe_file.stem,
            pat_str=self.FISH_TIKTOKEN_PATTERN,
            mergeable_ranks=self._ranks,
            special_tokens=self.all_special_tokens_with_ids,
        )

    @property
    def vocab_size(self) -> int:
        return self._tkt.n_vocab

    @property
    def pad_token_id(self) -> int:
        return self.all_special_tokens_with_ids[PAD_TOKEN]

    @property
    def eos_token_id(self) -> int:
        return self.all_special_tokens_with_ids[EOS_TOKEN]

    def get_vocab(self) -> dict[str, int]:
        # latin-1 mapeia cada byte 1:1 — sem colisões entre mergeables
        vocab = {data.decode("latin-1"): rank for data, rank in self._ranks.items()}
        vocab.update(self.all_special_tokens_with_ids)

        return vocab

    def convert_tokens_to_ids(self, token: str) -> int:
        if token in self.all_special_tokens_with_ids:
            return self.all_special_tokens_with_ids[token]

        rank = self._ranks.get(token.encode("latin-1"))

        return rank if rank is not None else self.all_special_tokens_with_ids[PAD_TOKEN]

    def encode(
        self, text: str, add_special_tokens: bool = False, allowed_special="all", **kwargs
    ) -> List[int]:
        allowed = (
            set(self.all_special_tokens_with_ids)
            if allowed_special == "all"
            else set()
        )
        ids: List[int] = []
        for i in range(0, len(text), self.TIKTOKEN_MAX_ENCODE_CHARS):
            chunk = text[i : i + self.TIKTOKEN_MAX_ENCODE_CHARS]
            ids.extend(
                self._tkt.encode(chunk, allowed_special=allowed, disallowed_special=set())
            )

        return ids

    def decode(self, tokens, **kwargs) -> str:
        return self._tkt.decode(tokens)
