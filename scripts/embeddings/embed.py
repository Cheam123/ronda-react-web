"""Turns text into vectors for Ronda's product suggestions, on this server.

Reads a JSON list on stdin: [{"id": "...", "type": "query" | "passage", "text": "..."}]
and writes [{"id": "...", "vector": [...]}] on stdout. Product knowledge is a
passage; an outlet's opportunity lines are queries. Runs fastembed (ONNX
Runtime, no PyTorch) with a small free model, so nothing is sent to an
outside service. The model is downloaded once into --cache.

    python embed.py --model BAAI/bge-small-en-v1.5 --cache storage/app/fastembed < in.json
"""

import argparse
import json
import sys


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--model", default="BAAI/bge-small-en-v1.5")
    parser.add_argument("--cache", default=None)
    args = parser.parse_args()

    items = json.load(sys.stdin)
    if not items:
        json.dump([], sys.stdout)
        return 0

    from fastembed import TextEmbedding

    model = TextEmbedding(model_name=args.model, cache_dir=args.cache)
    out = []
    for kind, embed in (("query", model.query_embed), ("passage", model.passage_embed)):
        batch = [item for item in items if item.get("type") == kind]
        if not batch:
            continue
        vectors = embed([item["text"] for item in batch])
        for item, vector in zip(batch, vectors):
            out.append({"id": item["id"], "vector": [round(float(x), 6) for x in vector]})

    json.dump(out, sys.stdout)
    return 0


if __name__ == "__main__":
    sys.exit(main())
