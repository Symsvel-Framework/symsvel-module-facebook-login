<?php

return [
    'receipt.title' => 'Suppression des données Facebook',
    'receipt.completed' => 'Votre demande concernant les données de Facebook Login a été traitée. Elle ne supprime pas votre compte local ni ses données métier.',
    'receipt.unavailable' => 'Cette confirmation est indisponible ou a expiré.',
    'cleanup.description' => 'Nettoyer les tentatives, reçus et barrières de révocation Facebook Login expirés.',
    'cleanup.batch' => 'Nombre maximal de lignes supprimées par table et par passage (1 à 1000).',
    'cleanup.locale' => 'Langue de sortie (en ou fr ; anglais par défaut pour les autres langues).',
    'cleanup.invalid_batch' => 'La taille du lot doit être un entier de 1 à 1000.',
    'cleanup.result' => 'Tentatives expirées supprimées : %attempts% ; reçus : %receipts% ; barrières de révocation : %fences%.',
    'cleanup.more' => 'Un lot a atteint sa limite. Relancez un passage si nécessaire.',
    'cleanup.failed' => 'Le nettoyage Facebook Login a échoué. Un passage partiel a pu aboutir ; vous pouvez réessayer.',
];
