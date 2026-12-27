# Runbook : mise en ligne des missions UGC prestation (#330)

**Pour qui :** la personne qui met en ligne et celle qui surveille ensuite.

**Règle à retenir :** migrer la base **avant** de servir le nouveau code, puis ne jamais revenir en arrière
sur ces migrations dès qu'une mission prestation existe.

## 1. Migrations concernées

| Migration | Ce qu'elle fait | Retour arrière après la première mission prestation |
|---|---|---|
| `2026_12_23_120000_add_prestation_to_missions_table` | Nature, description, lieu, adresse et période d'une mission | **Interdit** : la mission redevient une mission produit, son adresse et sa période sont perdues |
| `2026_12_24_090000_add_refunded_total_to_mission_payment_candidatures_table` | Total rendu au Producteur pour une place | **Interdit** : voir la section 3 |
| `2026_12_24_140000_add_place_closure_to_candidatures_table` | Raison et date de fermeture d'une place | **Interdit** : ni la Face ni le Producteur ne savent plus pourquoi la place est fermée |
| `2026_12_24_150000_rename_face_suspended_notification_type` | Le type de notification `ugc_face_suspended` devient `ugc_video_not_delivered` | Sans effet : le `down()` est vide, l'ancien nom révélait la suspension de la Face |

Aucune ne remplit les lignes existantes : les missions déjà en base restent des missions produit.

## 2. Mettre en ligne

Une fusion dans `main` met en ligne tout de suite : `.github/workflows/deploy.yml` lance `./deploy.sh` sur le
serveur. Ce script n'est pas dans le dépôt. **Avant de fusionner**, l'ouvrir sur le serveur et vérifier qu'il suit
l'ordre ci-dessous, la migration avant le rechargement de PHP. Sinon, le corriger d'abord.

1. Sauvegarder la base.
2. Migrer, avec l'ancien code encore servi : `php artisan migrate --force`.
3. Servir le nouveau code, puis `php artisan event:clear` et `php artisan queue:restart`.
4. Mettre le front en ligne après le serveur.

L'ancien code ignore les nouvelles colonnes : il fonctionne sur la base migrée. L'inverse est faux. Le nouveau
code lit `refunded_total`, `place_closed_reason` et `ugc_nature` : sans ces colonnes, les remboursements, les
revenus de l'admin et les listes de missions répondent en erreur.

Entre les étapes 2 et 3, l'ancien code peut encore écrire une notification `ugc_face_suspended`. Après
l'étape 3, compter ce qui reste :

```sql
SELECT COUNT(*) FROM notifications WHERE type = 'ugc_face_suspended';
```

Si le compte n'est pas à zéro, relancer la même mise à jour que la migration. Elle peut être rejouée sans risque :

```sql
UPDATE notifications SET type = 'ugc_video_not_delivered' WHERE type = 'ugc_face_suspended';
```

## 3. Pourquoi `down()` est interdit

Une place payante rendue en entier rend au Producteur ce qu'il a payé, part de WeAct comprise. Exemple : 44 000
payés, dont 36 000 pour la Face et 8 000 pour WeAct. `refunded_total` garde ces 44 000.

Sans cette colonne, seuls les 36 000 du séquestre se lisent comme rendus. Les 8 000 déjà rendus sont alors
**recomptés dans les revenus de WeAct**, une fois par place rendue. Remettre la colonne ne remet pas les
valeurs : la migration ne les recalcule pas.

## 4. Si le nouveau code pose problème

- Revenir à l'ancien **code** seulement, sans `migrate:rollback`.
- S'il existe déjà une mission prestation, ne pas revenir à l'ancien code non plus : il la traiterait comme une
  mission produit (envoi d'un colis, aucune période, aucun passage). Corriger en avant.

```sql
SELECT COUNT(*) FROM missions WHERE ugc_nature = 'prestation';
```

## 5. Surveiller : une place qui ne se ferme pas

Une place payée ne se ferme jamais sans rendre son argent, et la Face n'est pas suspendue tant que l'argent
n'est pas rendu. Si le remboursement échoue, rien ne change en base, une ligne `critical` est écrite dans les
logs et le contrôle horaire réessaie. Cause habituelle : le compte du Producteur est introuvable. Rétablir le
lien entre l'utilisateur et le Producteur suffit, le contrôle suivant ferme la place.
