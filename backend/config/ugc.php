<?php

declare(strict_types=1);

return [
    // Commission producteur UGC « produit seul » : 5 % de la valeur produit, plancher 2 500 FCFA (OI-1 : unique au publish).
    'commission_rate' => 0.05,
    'commission_floor' => 2500,
    // Complément de commission (#318) : en dessous de ce montant, il n'est pas réclamé ; l'écart compte quand
    // même pour les sanctions (décision PO 2026-12-19).
    'commission_supplement_min' => 500,
    // Nombre de vidéos figé pour « produit seul » (1 Unboxing + 1 Avis).
    'product_only_video_count' => 2,
    // Fenêtre d'acceptation Face d'un booking UGC payé, en jours (ancrée sur
    // commission_paid_at — D-2.5.c). Passé ce délai : expiration + demande de
    // remboursement de la commission Producteur.
    'acceptance_window_days' => 7,
    // Durées des chronos livrables (FR6/AR11), en jours — déclenchées par
    // « Produit reçu » (recu_le, story 3.3). `avis` est posé dès maintenant
    // pour figer le symbole mais n'est consommé qu'à l'épic 4 (la validation
    // de l'Unboxing démarre le chrono Avis).
    'deliverable_days' => [
        'unboxing' => 7,
        'avis' => 14,
        // Booking prestation (#320) : vidéo sur place à partir de la confirmation de passage, avis à
        // partir de la validation de la vidéo sur place. Lus par UgcDeadlineService selon la nature.
        'prestation_on_site' => 3,
        'prestation_avis' => 7,
    ],
    // Durée d'une suspension UGC, en jours. Source UNIQUE : fenêtre « terminer en
    // retard » (resumeForLateCompletion) ET levée automatique (ugc:enforce-suspensions)
    // valent suspended_at + N jours ; 5.2 l'affiche (reactivation_deadline). Ne pas
    // hardcoder 7 ailleurs (front compris).
    'suspension_days' => 7,
    // Minimum, en FCFA, de la rémunération d'un booking UGC direct pour une Face en « UGC payants
    // uniquement ». Montant BRUT saisi par le Producteur (montant_remuneration), avant frais et
    // commission (décision PO 2026-11-30). Source unique : lu aussi par l'API pour l'affichage.
    'paid_only_min_amount' => 5000,
    // Disque de stockage des médias livrables : disque PRIVÉ `local`
    // (storage/app/private, `serve => true`) — distinct du `public` du
    // portfolio FaceVideo (D7 / AC5). La lecture Producteur (URL signée) = 4.4.
    'storage_disk' => 'local',
    // Contraintes de validation du fichier livrable, lues par
    // UploadDeliverableRequest. `max_duration_seconds = null` : pas de plafond
    // de durée pour un livrable (un Avis peut être long — question PO #3).
    'media' => [
        'max_size_mb' => 200,
        'allowed_extensions' => ['mp4', 'mov', 'avi'],
        'allowed_mimetypes' => ['video/mp4', 'video/quicktime', 'video/x-msvideo'],
        'max_duration_seconds' => null,
    ],
    // SLA de validation Producteur d'un livrable (heures), ancré sur
    // Deliverable.submitted_at (entrée — ou ré-entrée — en in_review). TRACÉ
    // SEULEMENT (exposé via DeliverableResource.review_due_at) : aucun
    // enforcement en 4.3 (relance/auto-action = job dédié, calque 4.5).
    'deliverable_review_sla_hours' => 48,
    // TTL (minutes) des URLs vidéo/miniature SIGNÉES servies au Producteur sur
    // l'écran de validation 5A (UGC 4.4). Le disque privé `local` ne supporte
    // pas Storage::temporaryUrl (S3-only) → URL::temporarySignedRoute + route
    // signée hors api.token (un <video src> natif ne porte pas le header). TTL
    // court : borne la fuite d'une URL ; le refetch post-action la renouvelle.
    'video_url_ttl_minutes' => 30,
    // TTL (minutes) des URLs SIGNÉES des photos produit d'un booking UGC
    // (disque privé — jamais d'URL publique, contrairement aux photos de
    // mission qui vivent sur `public`). Calqué sur video_url_ttl_minutes :
    // même rationale (route signée hors api.token, TTL court, refetch renouvelle).
    'product_photo_url_ttl_minutes' => 30,
    // Seuils d'escalade des notifications de deadline livrable (4.5, OI-5 — PO-tunable).
    // Fractions de progress ASCENDANTES, alignées sur les paliers couleur du front
    // (ChronoBadge/ChronoRing : 0.4 ambre, 0.6 orange, 0.85 rouge ; teal = base, sans
    // notif). `shipments.last_notified_threshold` = nb de paliers déjà notifiés (0..N).
    'deadline_escalation_thresholds' => [0.4, 0.6, 0.85],
    // Fenêtre de reconfirmation post-acceptation d'une candidature mission UGC (heures,
    // ugc-9-1, D-9.1.b). Ancrée sur `candidatures.accepted_at`. Passé ce délai sans
    // reconfirmation, le sweep `ugc:expire-unreconfirmed-candidatures` dénoue la
    // candidature (refund escrow hybride au Producteur + libère le slot + réouverture).
    // Fallback 48 en dur (calque ExpireUnacceptedUgcDealsCommand : une clé absente
    // donnerait subHours(0) → cutoff = now() → balayage massif de tout l'encours).
    'reconfirm_window_hours' => 48,
    // Litige UGC (heures) : le Producteur peut contester la réception jusqu'à recu_le + N h,
    // borne incluse. L'API envoie la date limite, les écrans ne la calculent pas.
    'reception_contest_hours' => 72,
    // Litige UGC (jours) : la Face peut signaler un produit non reçu à partir de
    // shipped_at + N jours, borne incluse.
    'not_received_report_days' => 7,
    // Litige UGC (heures) : la Face peut signaler un produit abîmé ou différent jusqu'à
    // recu_le + N h, borne incluse (#314). Ses délais s'arrêtent tant que le litige est ouvert.
    'damage_report_hours' => 72,
    // Litige UGC (heures) : le Producteur d'un booking prestation peut signaler une fausse
    // confirmation de passage jusqu'à recu_le + N h, borne incluse (#321).
    'false_visit_report_hours' => 72,
    // Vérification de prix (jours) : une demande refusée par l'admin et jamais renvoyée expire N jours
    // après le refus (PriceReviewService::expiry).
    'price_review_correction_days' => 14,
    // Mission prestation (#332), en jours avant le dernier jour de la période de validité, ce jour-là inclus.
    'mission_prestation' => [
        // Date limite de candidature au plus tard : dernier jour de validité − N jours.
        'application_margin_days' => 7,
        // Dernier jour pour renoncer à une place confirmée : dernier jour de validité − N jours.
        'renounce_margin_days' => 7,
    ],
];
