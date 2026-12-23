# CountryMapper

Maps country names in Spanish or English to ISO 3166-1 alpha-2 codes.

```php
use APP\plugins\generic\XMLMetadataBuilder\classes\CountryMapper\CountryMapper;

$mapper = new CountryMapper();

$mapper->getCountryCode('Argentina');       // 'AR'
$mapper->getCountryCode('United Kingdom');  // 'GB'
$mapper->getCountryCode('México', 'es');    // 'MX', looking first in Spanish
```

Accents, case and extra spaces are ignored. Common variants are included, such as "EE.UU.", "UK" and "Holanda", and similar names are matched.

The names are in `data/country_codes_es.php` and `data/country_codes_en.php`, as arrays of `'country name' => 'CODE'`.
