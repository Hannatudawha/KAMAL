<?php
/**
 * Generates semantic/ecocollect.ttl from the live MySQL data so the RDF graph
 * and the relational database describe the same domain.
 *   php semantic/export_rdf.php > semantic/ecocollect.ttl
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$pdo = App\Core\Database::pdo();
$lit = fn(string $s) => '"' . addcslashes($s, "\"\\\n\r") . '"';
$slug = fn(string $s) => trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-');

echo <<<TTL
@prefix eco:  <https://ecocollect.example.org/ontology#> .
@prefix ex:   <https://ecocollect.example.org/id/> .
@prefix rdf:  <http://www.w3.org/1999/02/22-rdf-syntax-ns#> .
@prefix rdfs: <http://www.w3.org/2000/01/rdf-schema#> .
@prefix owl:  <http://www.w3.org/2002/07/owl#> .
@prefix xsd:  <http://www.w3.org/2001/XMLSchema#> .
@prefix schema: <https://schema.org/> .

# ---------------------------------------------------------------- ontology
eco:RecyclingCategory a owl:Class ; rdfs:label "Recycling category" ;
    rdfs:comment "A group of recyclable materials handled by the same stream." .
eco:MaterialType a owl:Class ; rdfs:label "Material type" ;
    rdfs:comment "A specific recyclable material a contributor can offer." .
eco:CollectionPoint a owl:Class ; rdfs:subClassOf schema:Place ; rdfs:label "Collection point" ;
    rdfs:comment "A depot or drop-off point that accepts certain materials." .
eco:City a owl:Class ; rdfs:label "City" .

eco:inCategory a owl:ObjectProperty ; rdfs:label "in category" ;
    rdfs:domain eco:MaterialType ; rdfs:range eco:RecyclingCategory .
eco:acceptsMaterial a owl:ObjectProperty ; rdfs:label "accepts material" ;
    rdfs:domain eco:CollectionPoint ; rdfs:range eco:MaterialType .
eco:acceptedAt a owl:ObjectProperty ; owl:inverseOf eco:acceptsMaterial ; rdfs:label "accepted at" .
eco:locatedIn a owl:ObjectProperty ; rdfs:domain eco:CollectionPoint ; rdfs:range eco:City .
eco:measuredIn a owl:DatatypeProperty ; rdfs:domain eco:MaterialType ; rdfs:range xsd:string .
eco:minPickupQty a owl:DatatypeProperty ; rdfs:domain eco:MaterialType ; rdfs:range xsd:decimal .
eco:openingHours a owl:DatatypeProperty ; rdfs:domain eco:CollectionPoint ; rdfs:range xsd:string .


TTL;

echo "# ---------------------------------------------------------------- categories\n";
foreach ($pdo->query('SELECT * FROM recycling_categories ORDER BY id') as $c) {
    printf("ex:category-%s a eco:RecyclingCategory ;\n    rdfs:label %s ;\n    rdfs:comment %s .\n\n",
        $c['slug'], $lit($c['name']), $lit((string)$c['description']));
}

echo "# ---------------------------------------------------------------- material types\n";
$sql = 'SELECT m.*, rc.slug FROM material_types m JOIN recycling_categories rc ON rc.id = m.category_id WHERE m.is_active = 1 ORDER BY m.id';
foreach ($pdo->query($sql) as $m) {
    printf("ex:material-%s a eco:MaterialType ;\n    rdfs:label %s ;\n    eco:inCategory ex:category-%s ;\n    eco:measuredIn %s ;\n    eco:minPickupQty \"%s\"^^xsd:decimal .\n\n",
        $slug($m['name']), $lit($m['name']), $m['slug'], $lit($m['unit']), $m['min_pickup_qty']);
}

echo "# ---------------------------------------------------------------- cities\n";
foreach ($pdo->query('SELECT DISTINCT city FROM collection_points') as $c) {
    printf("ex:city-%s a eco:City ; rdfs:label %s .\n\n", $slug($c['city']), $lit($c['city']));
}

echo "# ---------------------------------------------------------------- collection points\n";
$acc = $pdo->query('SELECT cpm.point_id, m.name FROM collection_point_materials cpm JOIN material_types m ON m.id = cpm.material_type_id WHERE m.is_active = 1 ORDER BY cpm.point_id, m.id')->fetchAll();
$byPoint = [];
foreach ($acc as $a) { $byPoint[$a['point_id']][] = 'ex:material-' . $slug($a['name']); }
foreach ($pdo->query('SELECT * FROM collection_points WHERE is_active = 1 ORDER BY id') as $p) {
    printf("ex:point-%s a eco:CollectionPoint ;\n    rdfs:label %s ;\n    schema:address %s ;\n    eco:locatedIn ex:city-%s ;\n    eco:openingHours %s ;\n    eco:acceptsMaterial %s .\n\n",
        $slug($p['name']), $lit($p['name']), $lit($p['address']), $slug($p['city']), $lit((string)$p['opening_hours']),
        implode(",\n        ", $byPoint[$p['id']] ?? []));
}
