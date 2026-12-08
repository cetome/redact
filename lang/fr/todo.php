<?php

// « Éléments à compléter » : tout ce qui manque encore sur une version de produit (App\Assessment\Remaining).
return [
    'title' => 'Éléments à compléter',
    'intro' => 'Tout ce qui manque encore sur cette version, étape par étape. Chaque ligne ouvre l’endroit où le compléter.',
    'count' => '{1} 1 élément à compléter|[2,*] :count éléments à compléter',
    'see_all' => 'Voir la liste',
    'open_step' => 'Ouvrir l’étape',
    'nothing' => 'Plus rien à compléter',
    'nothing_help' => 'Toutes les étapes de cette version sont complètes.',
    'later' => 'Après le reste',
    'missing' => 'Manque :',
    'columns' => [
        'what' => 'Élément',
        'missing' => 'Ce qui manque',
        'state' => 'État',
    ],
    'filter' => 'Filtrer la liste',
    'filter_placeholder' => 'Exigence, actif, E.Info…',
    'filter_none' => 'Aucun élément ne correspond',
    'description' => [
        'text' => 'Description du produit',
        'text_detail' => 'Décrivez ce qu’est le produit',
        'identifier' => 'Modèle ou identifiant',
        'identifier_detail' => 'Ajoutez un modèle, ou un identifiant de cette version',
    ],
    'scoping' => [
        'unanswered' => 'Questions de périmètre',
        'unanswered_detail' => 'Répondez aux questions qui déterminent les articles et les parties de l’EN 18031 applicables',
        'unconfirmed' => 'Périmètre à confirmer',
        'unconfirmed_detail' => 'Vérifiez les articles et les parties applicables, puis confirmez-les',
        'stale' => 'Périmètre à confirmer de nouveau',
        'stale_detail' => 'Le périmètre a changé depuis sa confirmation',
    ],
    'risks' => [
        'none' => 'Analyse de risques',
        'none_detail' => 'Aucun risque pour l’instant',
        'risk' => 'Risque :n',
        'fields' => [
            'impact' => 'impact',
            'likelihood' => 'vraisemblance',
            'articles' => 'article concerné',
            'remediation' => 'remédiation',
            'residual' => 'niveau résiduel',
        ],
        'no_risk' => 'Applicable, mais aucun risque ne concerne cet article',
        'risks_out_of_scope' => 'Des risques concernent cet article, mais le périmètre l’écarte',
    ],
    'inventory' => [
        'empty' => 'Rien dans la liste : ajoutez des entrées, ou indiquez que le produit n’en a pas',
    ],
    'changes' => [
        'decide' => 'Changement significatif depuis la version :label',
        'decide_detail' => 'Décidez si le changement est significatif',
    ],
    'evaluate' => [
        'not_started' => '{1} 1 arbre de décision non commencé|[2,*] :count arbres de décision non commencés',
        'incomplete' => 'Le chemin ou le résultat manque',
        'invalid' => 'Le résultat ne peut pas être atteint depuis la dernière question répondue',
        'recheck' => 'À revérifier à cause du changement significatif : confirmez-le ou modifiez-le',
        'unlinked' => 'À lier dans l’inventaire avant de pouvoir suivre son arbre de décision',
    ],
    'units' => [
        'inconclusive' => 'Enregistré INCONCLUSIVE : un résultat est nécessaire avant l’approbation',
    ],
    'conformity' => [
        'route' => 'Procédure d’évaluation de la conformité',
        'route_detail' => 'Choisissez la procédure',
        'conflict' => 'Procédure à changer',
    ],
    'review' => [
        'submit' => 'Soumettre à la revue',
        'submit_detail' => 'Une fois le reste complet',
        'approve' => 'Décision finale de la revue',
        'approve_detail' => 'La version est en revue',
    ],
    'declaration' => [
        'manufacturer' => 'Nom et adresse du fabricant',
        'signatory' => 'Signataire et fonction',
        'place' => 'Lieu d’établissement',
        'date' => 'Date d’établissement',
        'field_detail' => 'Nécessaire sur la déclaration UE de conformité',
        'certificate_detail' => 'À enregistrer une fois délivré par l’organisme notifié',
    ],
];
