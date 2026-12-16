<?php
// Kopieer dit bestand naar config.php (in dezelfde map als api.php) en vul de twee waarden in.
// Nog veiliger: zet het als "badkamer-config.php" één map HOGER dan de website-map, buiten de webroot.
// Deel deze waarden met niemand en zet ze nooit in GitHub.
return [
  // Airtable-sleutel: airtable.com/create/tokens, scopes data.records:read en data.records:write,
  // alleen voor de base "Exact Sync - TESTOMGEVING (99)"
  'airtable_token' => '',
  // Noodcode voor beheer (werkt als er geen beheerder meer kan inloggen)
  'access_code' => '',
  // Alleen voor deploy-pull.php (reserve-deploy): fine-grained GitHub-token, alleen deze repo, Contents: Read-only
  'github_token' => '',
];
