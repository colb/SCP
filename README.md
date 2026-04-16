# SCP — Simple Capacity Planning

Un fichier PHP et une base SQLite. Parce que Kubernetes c'était trop pour savoir combien de racks il reste.

## Lancer en 30 secondes

```bash
cd dc-capacity
php -S 127.0.0.1:8080
```

Puis ouvrir http://127.0.0.1:8080/

Au premier lancement, une base SQLite `dc.sqlite` est créée avec 2 sites et 8 cages de démo,
des racks et 12 mois de relevés entièrement fictifs — probablement plus à jour que vos vraies données.

## Passer à MariaDB parce que si un jour je me sert vraiment de ce truc, ça sera utile

1. Créer la base avec `schema.sql`.
2. Dans `db.php`, mettre `USE_MYSQL` à `true` et renseigner les credentials.
3. Supprimer `dc.sqlite` (plus utilisé, comme la doc de l'ancienne infra).

## Ce que ça fait

**Dashboard** : vue d'ensemble de toutes les cages avec code couleur (vert/orange/rouge) sur chaque ratio.
Vert = pas encore de problème. Rouge = déjà trop tard.

- Occupation (racks actifs / positions)
- Tapoff (power installé / contractualisé)
- Max / installé (risque de trip)
- Max / contracted (oversubscription théorique, alias "optimisme")
- Réel / contracted (dernier pic mesuré)
- Foisonnement (pic / somme des max — ce que les gens appellent "diversity factor" quand ils veulent avoir l'air sérieux)

**Fiche cage** : KPI détaillés + graphique historique 12 mois + saisie de relevé mensuel.
Pour les équipes qui notent leurs relevés. Elles existent.

**Simulateur** : "j'ai besoin de X racks à Y kW, quelles cages peuvent accueillir ?"
Répond "insuffisant" la plupart du temps.

**Saisie** : création de sites et cages depuis le dashboard, ajout/maj de relevés depuis la fiche cage.
Pas d'import Excel. C'est un choix.

## Pistes pour la suite

Consignées dans `ROADMAP.md`, pour ne pas les perdre et ne jamais vraiment les faire.
