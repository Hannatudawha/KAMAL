#!/usr/bin/env python3
"""Execute the SPARQL queries against ecocollect.ttl with rdflib and save the outputs.

    pip install rdflib
    python3 semantic/run_sparql.py

Writes for each query: outputs/<name>.txt (table), .csv and .srj (SPARQL JSON results),
plus outputs/graph_stats.txt (resource / triple / class counts).
"""
import pathlib
import sys

from rdflib import Graph, RDF, OWL

HERE = pathlib.Path(__file__).resolve().parent
OUT = HERE / "outputs"
OUT.mkdir(exist_ok=True)

g = Graph()
g.parse(HERE / "ecocollect.ttl", format="turtle")

# ---- graph statistics (evidence for >=15 resources, >=30 triples, >=3 classes)
subjects = set(g.subjects())
resources = {n for n in subjects | set(g.objects()) if not hasattr(n, "language") and n.__class__.__name__ == "URIRef"}
classes = set(g.subjects(RDF.type, OWL.Class))
instances = {s for s, o in g.subject_objects(RDF.type) if o in classes}
stats = [
    f"Triples:                 {len(g)}",
    f"Distinct URI resources:  {len(resources)}",
    f"Domain classes (owl):    {len(classes)} -> {', '.join(sorted(c.split('#')[-1] for c in classes))}",
    f"Class instances:         {len(instances)}",
]
for c in sorted(classes):
    stats.append(f"  {c.split('#')[-1]:<20} {len(set(g.subjects(RDF.type, c)))} instances")
(OUT / "graph_stats.txt").write_text("\n".join(stats) + "\n")
print("\n".join(stats), "\n")

for rq in sorted((HERE / "queries").glob("*.rq")):
    res = g.query(rq.read_text())
    names = [str(v) for v in res.vars]
    rows = [[("" if v is None else str(v)) for v in row] for row in res]
    widths = [max(len(n), *(len(r[i]) for r in rows)) if rows else len(n) for i, n in enumerate(names)]
    line = lambda cells: " | ".join(c.ljust(w) for c, w in zip(cells, widths))
    table = [f"# {rq.name}", line(names), "-+-".join("-" * w for w in widths), *map(line, rows), f"({len(rows)} rows)"]
    (OUT / f"{rq.stem}.txt").write_text("\n".join(table) + "\n")
    (OUT / f"{rq.stem}.csv").write_bytes(res.serialize(format="csv"))
    (OUT / f"{rq.stem}.srj").write_bytes(res.serialize(format="json"))
    print("\n".join(table), "\n")

sys.exit(0)
