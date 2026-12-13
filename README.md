# mojibake

Répare le texte cassé par un mauvais encodage : `cafÃ©` redevient `café`, un export Excel ou un dump phpMyAdmin redevient lisible. Un seul fichier PHP, aucune dépendance, rien n'est envoyé sur le réseau.

Fixes text that was decoded as Windows-1252 instead of UTF-8. One PHP file, zero dependencies, fully offline.

```
Amina,YaoundÃ©,cafÃ© dÃ©jÃ  payÃ©,10â‚¬
```

devient / becomes :

```
Amina,Yaoundé,café déjà payé,10€
```

Ne retapez pas l'exemple au clavier. Dans la ligne cassée, le caractère juste après Ã est U+00A9 (©), pas la lettre é. Copiez la ligne.

Do not retype the sample. In real mojibake the byte after `Ã` is U+00A9, not the letter é. Copy the line above.

## Essai en 30 secondes

```bash
php mojibake.php --self-test
php mojibake.php --file examples/broken.csv
php mojibake.php --file examples/broken.csv --apply
php mojibake.php --dir ./exports --ext csv,sql,txt,json
```

Sans `--apply`, rien n'est modifié. Le code de sortie `1` veut dire « il y a quelque chose à corriger » (pratique en CI). `--apply` écrit le fichier et garde l'original dans `*.mojibake.bak`.

Without `--apply` nothing is written. Exit code `1` means a dry-run found damage. `--apply` rewrites the file and keeps `*.mojibake.bak`.

## Depuis PHP / from PHP

```php
require 'src/mojibake.php';

$result = mojibake_repair(file_get_contents('export.csv'));
if ($result['changed']) {
    file_put_contents('export.csv', $result['output']);
}
```

`mode` vaut `mojibake` (UTF-8 mal décodé, y compris un double encodage), `cp1252` (fichier Excel « ANSI » qui n'est pas de l'UTF-8 valide), `unchanged` ou `binary`.

## Ce que ça répare

| Cassé | Corrigé |
| --- | --- |
| accents français : é è ê à ç ù œ € « » | oui, une ou deux fois encodés |
| apostrophes et tirets Word : ’ “ ” — … | oui |
| BOM affiché `ï»¿` | retiré |
| CSV Windows-1252 brut (`0xE9` pour é) | décodé en UTF-8 |

Les fichiers propres ne bougent pas : français, allemand (`Größe`, `Äpfel`), portugais (`ação`), `Âge`, emoji déjà corrects.

Clean French, German, and Portuguese text is left alone, including `Âge` and emoji that are already valid UTF-8.

## Limites

- Les fichiers de plus de 32 Mo sont ignorés.
- Le mojibake d'emoji (`ðŸ˜Š`) n'est pas touché : le `ð` est une vraie lettre, le corriger au hasard abîmerait l'islandais.
- Un triple encodage de certains signes (le tiret cadratin, dont un octet n'existe pas en Windows-1252) peut rester partiel. Le cas réel, simple ou double, est couvert.
- Si le fichier entier est de l'UTF-8 valide, il est traité comme du mojibake. S'il n'est pas de l'UTF-8 valide, il est lu comme du Windows-1252.

## Pourquoi c'est un outil, pas une blague

phpMyAdmin, Excel « CSV (séparateur : point-virgule) », et un `utf8_decode()` oublié produisent exactement ces octets. Le script ne devine pas avec un modèle : il réinterprète les octets Windows-1252 et n'accepte le résultat que si la séquence UTF-8 est valide et que le texte devient moins « cassé ». `php mojibake.php --self-test` rejoue ces cas.

## Tests

```bash
php tests/run.php
```

PHP 8.1+. Aucune extension requise (`mbstring` et `iconv` ne sont pas utilisés).
