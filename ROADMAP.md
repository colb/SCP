# SCP — Pistes d'amélioration

Consignées ici pour avoir bonne conscience. Probabilité d'implémentation inversement proportionnelle à la distance dans le document.

## Court terme (une page / une session chacune)

- **Projection saturation** — régression linéaire sur les 6 derniers relevés → "saturation estimée dans N mois". Parce que les équipes préfèrent une courbe qui prédit la catastrophe plutôt que de commander des baies avant.
- **Vue bilan mensuel** — tableau croisé cages × mois, pic kW en cellules. Pour les réunions où tout le monde regarde le même écran en faisant semblant de comprendre.
- **Édition inline des cages** — modifier nom, positions, kW contractés depuis la fiche. Aujourd'hui c'est create-only, comme la plupart des processus d'entreprise.
- **Import CSV relevés** — uploader un fichier `cage_id,mois,energie_kwh,pic_kw`. Pour les équipes qui saisissent leurs relevés dans Excel depuis 2009 et ne changeront jamais.

## Moyen terme

- **PUE par site** — champ PUE dans les relevés mensuels, calcul IT vs total. Indispensable pour les slides "green IT" du COMEX.
- **Alertes visuelles** — bannière rouge sur la fiche cage si un ratio dépasse un seuil. Comme si la couleur rouge sur le dashboard ne suffisait pas à alerter qui que ce soit.
- **Recherche globale de rack** — barre de recherche dans le header. Pour retrouver ce rack dont personne ne sait dans quelle cage il est, parce que le plan de câblage date de 2017.
- **Auth minimaliste** — table `users` + session PHP. Un seul login pour partager l'outil en équipe, parce qu'envoyer le lien en clair dans Slack c'est bien aussi.

## Plus tard

Entendre par "plus tard" : jamais, sauf si quelqu'un ouvre une issue.

- **Export PDF mensuel** — fiche de synthèse par site. Pour imprimer et mettre dans un classeur que personne ne lit.
- **Historique de statut des racks** — table `rack_history` pour tracer quand un rack est passé de libre à actif. Utile en théorie. En pratique, personne ne met à jour le statut dans la journée de toute façon.
