<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

final class Privacy
{
    public const SCOPE_PERSON = 'person';

    public const SCOPE_LINE = 'line';

    public const SCOPE_CATALOG = 'catalog';

    public const SCOPE_LABEL = 'label';

    private const MASK = '***';

    private const MAX_DEPTH = 32;

    private const MAX_STRUCTURE_BYTES = 200000;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    private const MAX_CACHED_KEYS = 5000;

    private const MAX_CACHED_BYTES = 200;

    /**
     * Ordinary names that only look like a secret or a document.
     */
    private const HARMLESS = '/_(?:(?:loyalty|reward|bonus)_(?:tokens?|jetons?)'
        . '|(?:tokens?|jetons?)_(?:earned|spent|balance|points?)|nutrition_salts?|order_keywords?'
        . '|password_protected|secret_(?:message|santa)|secretari?at?|secretaire|secretary'
        . '|(?:(?:etui|couleur|colou?r|housse|protege|porte|pochette|couverture|cover|case|funda|custodia'
        . '|cobertura|porta)s?_'
        . '(?:de_|du_|pour_|for_|per_)?)+'
        . '(?:passe?ports?|pasaporte|passaporto|cartes?|cards?|tarjetas?)'
        . '|(?:passport|card)_(?:cover|case|wallet|holder_colou?r))(?=_)/';

    /**
     * Secrets, searched anywhere in the bare name.
     */
    private const SECRET_NAME = '/passw(?:or)?[dt]|kennwort|passphrase|contrasena|secret|token|credential'
        . '|fingerprint|reset_proof'
        . '|(?:api|private|auth|encryption|signing)_?key|(?:order|session|verification|activation|consumer)_key'
        . '|mot_?de_?passe|cle_?(?:secrete|privee)|wp_?nonce|auth_?nonce|salt_?key|user_?salt|_(?:jwt|bearer)_$/';

    /**
     * Secrets on a person, ordinary words on a product.
     */
    private const PERSON_SECRET = '/signature|empreinte|jeton|_salts?_|_nonces?_|^_pass_$/';

    /**
     * Secrets, searched as whole words in the table and column names together.
     */
    private const SECRET_WORDS = '/_(?:tokens?|secrets?|passwords?|passwd|passphrase|pwd|mdp|credentials?'
        . '|mot_de_passe|user_?pass|otp|totp|2fa|code_pin|(?:access|auth)_code|api_?keys?|cle_(?:d_)?api'
        . '|cle_(?:secrete|privee)|(?:private|auth|access|order|session|consumer|licen[cs]e|webhook|secure'
        . '|security|encryption|signing)_key)_/';

    /**
     * The only names dropped from a product attribute.
     */
    private const COMPOUND_SECRET = '/(?:access|api|auth|secret|private|client)_?(?:tokens?|keys?|secrets?)_/';

    /**
     * Bank details, payment cards and identity documents, from the start of a word.
     */
    private const PRIVATE_DATA = '/_(?:iban|bank_?account|bank_(?:details|code|info)|routing_number'
        . '|sort_code|account_holder'
        . '|(?:swift|bic)_?code_|compte_bancaire|code_(?:banque|guichet)|cuenta_bancaria|conto_corrente'
        . '|numero_(?:de_|di_)?(?:compte|cuenta|conto)_(?!client)'
        . '|(?:credit_?|debit_?)?card_?(?:numbers?|num_|no_|exp(?!er|ed|ired|ress)'
        . '|holder|cv[cv]|digits|masked|pan_|pin_|first_?(?:six|6|four|4)'
        . '|last(?!_(?:name|visit|use|order|purchase|update|scan|seen)))'
        . '|credit_card_account|masked_(?:card|pan)|pan_number|exp(?:iry|iration)?_(?:month|year)_'
        . '|cc_?(?:num|last|exp(?!ress|ired)|owner|cid|cv[cv])'
        . '|last_?(?:4_(?:$|digit)|four(?!_(?:week|month|day|year|order)))|last4'
        . '|cb_?masque|(?:numero|num|no|n)_(?:de_|di_)?(?:la_)?(?:carte|carta|tarjeta|cb)_'
        . '|(?:carte|cb|tarjeta|carta)_(?:numero|exp(?!ed|ress)|crypto)|carte_(?:bancaire|bleue)_'
        . '|cv[cv]2?_|cryptogramme'
        . '|pass(?:e?port|aporto)|pasaporte'
        . '|(?:reisepass|(?:personal)?ausweis)(?!_?(?:hu?e?lle|tasche|etui|halter|mappe|cover))'
        . '|dni_|nif_|ssn_|cpf_(?!opt|formation|montant|amount|dossier)|cni_'
        . '|codice_fiscale|national_id_|social_security|securite_sociale|identity_(?:card|number|document)'
        . '|driv(?:ing|er|ers)_licen[cs]e|permis_de_conduire|carta_(?:di_|d_)?identita|documento_(?:de_)?identidad'
        . '|(?:carte|piece|document|numero)_(?:nationale_)?(?:d_)?identite)/';

    /**
     * Gift card codes: whoever reads them can spend them.
     */
    private const GIFT_CODES = '/_(?:gift_?(?:cards?_?|certificate_|voucher_)?(?:code|number|pin_|share)|ywgc_code'
        . '|gift_?cards_(?:redeemed_)?$|(?:codice|codigo)_regalo|(?:carte|cheque|bon)_cadeau_(?:code|numero)'
        . '|(?:code|numero)_(?:carte|cheque|bon)_cadeau)/';

    /**
     * Private on a person but ordinary on a product option: IP44, a rib, a Bic pen.
     */
    private const PERSON_DATA = '/_(?:bic|swift(?!_(?:delivery|shipping))|rib|nie|nir|nss|pan'
        . '|ips?(?!_(?:country|city|region|rating))|ipv4|ipv6'
        . '|ip_?addr(?:ess)?|remote_addr|(?:x_)?forwarded_for'
        . '|(?:gift|gift_card|gift_receiver)_message(?!_(?:id|available)))_/';

    private const LOYALTY_CARDS = '/_(?:(?:loyalty|fidelity|fidelite|member|membership|vip|club|stamp|gift)_?cards?'
        . '|(?:(?:numero|num|no|n)_(?:de_|di_)?(?:la_)?)?(?:cartes?_(?:de_)?(?:fidelite|membre|adherent|vip|club)'
        . '|carta_(?:di_)?fedelta|tarjeta_(?:de_)?(?:fidelidad|socio|cliente)))(?=_)/';

    /**
     * Product options that only sound private: a card holder is also a leather good.
     */
    private const LINE_HARMLESS = '/(?<!_card|_carte|_credit|_debit|_payment|_bank|_cc|_cb)'
        . '_(?:(?:card|passe?port)_holder(?!_(?:name|number|nom|numero))|cvc|expir(?:y|ation)_year)(?=_)/';

    /**
     * Fields holding a card number whatever the text says.
     */
    private const CARD_FIELD = '/_(?:cards?|(?:credit|debit)cards?|cc|cb|cartes?|tarjetas?|carta'
        . '|kredit_?karten?|karten_?nummer)_(?!(?:[a-z0-9]+_)*(?:id|transaction|order|reference|ref|tracking)_)/';

    private const KEPT_NAME = '/(?!)/';

    private const PAIR_NAMES = [
        'key', 'meta_key', 'name', 'label', 'title', 'field', 'id', 'code', 'attribute_code',
        'question', 'type', 'slug', 'display_key', 'display_name', 0,
    ];

    private const PAIR_VALUES = [
        'value', 'meta_value', 'content', 'print_value', 'answer', 'text', 'display_value', 'value_cart',
        'values', 'val', 'response', 'user_value', 'data',
    ];

    /**
     * Secrets written in a text or in a link.
     */
    private const TEXT_SECRETS = [
        '/((?:^|[#?&;\s])[a-z0-9_.\[\]-]{0,40}(?:token|secret|passw(?:or)?d|pwd|api_?key|cv[cv]|iban)'
            . '[a-z0-9_.\[\]-]{0,40}=)[^&\s"\'<>]+/i',
        '/((?:^|[#?&;\s])[a-z0-9_.-]{0,40}signature=)[^&\s"\'<>]{16,}/i',
        '/([\["\'][a-z0-9_.-]{0,40}(?:token|secret|passw(?:or)?d|api_?key|cv[cv]|iban)'
            . '[a-z0-9_.-]{0,40}[\]"\']\s{0,3}(?::|=>)\s{0,3}["\']?)[^"\',}\s]+/i',
        '/(<[a-z0-9_:-]{0,40}(?:token|secret|passw(?:or)?d|api_?key|cv[cv]|iban)[a-z0-9_:-]{0,40}>)[^<]+/i',
        '/((?:\b|%26|%3F)key(?:=|%3D))wc_order_[a-z0-9]+/i',
        '/\b((?:cv[cv]2?|cryptogramme|mot de passe|password|passwort|kennwort|mdp|contrase(?:n|\xC3\xB1)a)'
            . '\s{0,3}[:=]\s{0,3})[^\s,;&"\'<>]+/i',
        '/\b((?:passe?port|pasaporte|passaporto|cni)(?:\s{0,2}(?:number|num(?:e|\xC3\xA9)ro'
            . '|n(?:\xC2[\xB0\xBA]|o)?)\.?)?[\s:=#.-]{1,4})(?=[a-z]{0,9}\d)[a-z0-9]{6,}/i',
        '/\b((?:dni|nif|nie)[\s:.-]{0,4})(?:[xyz]|\d)\d{7}[\s-]?[a-z]\b/i',
        '/\b(rib(?:\s{0,2}n(?:\xC2[\xB0\xBA]|o)?)?[\s:.-]{1,4})\d{5}[\s.-]{0,3}\d{5}[\s.-]{0,3}[a-z0-9]{11}'
            . '[\s.-]{0,3}\d{2}\b/i',
        '/\b(ccc[\s:.-]{1,4})\d(?:[\s.-]{0,3}\d){19}\b/i',
        '/\b(bearer[\s:]{1,3})(?=[a-z._~+\/-]*\d)[a-z0-9._~+\/=-]{10,}/i',
        '/\b((?:[sr]k_(?:live|test)|whsec)_)[a-z0-9]{8,}/i',
    ];

    /**
     * A text about a payment: numbers are read with any separator.
     */
    private const PAYMENT_TEXT = '/(?<![a-z0-9])(?:cb|cartes?|cards?|visa|mastercard|amex|tarjetas?|carta|bic|virement'
        . '|cuenta|transfer)(?![a-z0-9])|iban|\brib|compte/i';

    /**
     * Links and visitor ids hold random numbers, never bank details.
     */
    private const OPAQUE = '/(https?:\/\/[^\s"\'<>]+|\b[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\b)/i';

    private const SEPARATOR = '(?:[\s.\/_-]|&nbsp;|\xC2\xA0|\xE2\x80[\x80-\x95\xAF])';

    /**
     * Countries whose account numbers follow a known shape, so that a tax number is never taken for one.
     */
    private const IBAN_SHAPE = '/^(?:(?:AE|AT|BA|BE|CZ|DE|DK|EE|ES|FI|HR|HU|IL|IS|LT|ME|NO|PL|PT|RS|SE|SI|SK'
        . '|TL|VA|XK)\d+'
        . '|(?:BG|GB|IE|LV|NL|RO)\d\d[A-Z]{4}[A-Z0-9]+|(?:IT|SM)\d\d[A-Z]\d{10}[A-Z0-9]+|(?:FR|MC)\d{12}[A-Z0-9]+\d\d'
        . '|(?!A[ET]|B[AEG]|CZ|D[EK]|E[ES]|F[IR]|GB|H[RU]|I[ELST]|L[TV]|M[CE]|N[LO]|P[LT]|R[OS]|S[EIKM]'
        . '|TL|VA|XK)[A-Z0-9]+)$/';

    private const IBAN_LENGTHS = 'AD24AE23AL28AT20AZ28BA20BE16BG22BH22BR29BY28CH21CR22CY28CZ24DE22DK18DO28EE20EG29'
        . 'ES24FI18FO18FR27GB22GE22GI23GL18GR27GT28HR21HU28IE22IL23IQ23IS26IT27JO30KW30KZ20LB28LC32LI21LT20'
        . 'LU20LV21MC27MD24ME22MK19MR27MT31MU30NL18NO15PK24PL28PS29PT25QA29RO24RS22SA24SC31SE24SI19SK24SM27'
        . 'ST25SV28TL23TN24TR26UA29VA22VG24XK20';

    private const ACCENTS = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u',
        'û' => 'u', 'ü' => 'u', 'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ç' => 'c', 'È' => 'e', 'É' => 'e', 'Ê' => 'e',
        'Í' => 'i', 'Î' => 'i', 'Ñ' => 'n', 'Ó' => 'o', 'Ô' => 'o', 'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u',
        '°' => ' ', 'º' => ' ',
    ];

    private static $forbiddenCache = [];

    private static $ibanLengths;

    /**
     * Value allowed to leave the shop for this field, null when nothing may leave.
     */
    public static function filterValue($prefix, $name, $value, $scope = self::SCOPE_PERSON)
    {
        if (self::isForbiddenEntry($prefix, $name, $scope)) {
            return null;
        }

        return self::cleanText((string) $value, $prefix . $name, $scope, 0);
    }

    public static function isForbidden($prefix, $name, $scope = self::SCOPE_PERSON)
    {
        $id = $scope . '|' . $prefix . '|' . $name;
        $isCached = strlen($id) <= self::MAX_CACHED_BYTES;
        if (isset(self::$forbiddenCache[$id])) {
            return self::$forbiddenCache[$id];
        }
        if (count(self::$forbiddenCache) >= self::MAX_CACHED_KEYS) {
            self::$forbiddenCache = [];
        }
        $forbidden = self::isSecret($prefix, $name, $scope);
        if (!$forbidden && $scope !== self::SCOPE_CATALOG && !self::isKept($name)) {
            $forbidden = self::isPrivate(self::normalize($prefix . $name), $scope);
        }
        if ($isCached) {
            self::$forbiddenCache[$id] = $forbidden;
        }

        return $forbidden;
    }

    private static function isForbiddenEntry($prefix, $name, $scope)
    {
        if (self::isForbidden($prefix, $name, $scope)) {
            return true;
        }

        return $scope !== self::SCOPE_CATALOG && strlen((string) $name) >= 15
            && self::maskText((string) $name, false) !== (string) $name;
    }

    public static function isSecret($prefix, $name, $scope = self::SCOPE_PERSON)
    {
        $bare = self::normalize($name);
        if (self::isKept($name)) {
            return preg_match(self::COMPOUND_SECRET, $bare) === 1;
        }

        return preg_match(self::SECRET_WORDS, self::normalize($prefix . $name)) === 1
            || preg_match(self::SECRET_NAME, $bare) === 1
            || ($scope === self::SCOPE_PERSON && preg_match(self::PERSON_SECRET, $bare) === 1);
    }

    public static function isPrivateTable($name)
    {
        $table = self::normalize($name);

        return preg_match(self::SECRET_WORDS, $table) === 1 || self::isPrivate($table, self::SCOPE_PERSON);
    }

    /**
     * Free text typed by a person: bank details and secrets are masked, the rest is kept.
     */
    public static function maskNote($text)
    {
        return self::maskText($text, true);
    }

    private static function isPrivate($normalized, $scope)
    {
        if (preg_match(self::GIFT_CODES, $normalized) === 1) {
            return true;
        }
        if ($scope === self::SCOPE_PERSON && preg_match(self::PERSON_DATA, $normalized) === 1) {
            return true;
        }

        if ($scope === self::SCOPE_LINE) {
            $normalized = (string) preg_replace(self::LINE_HARMLESS, '', $normalized);
        }

        return preg_match(self::PRIVATE_DATA, (string) preg_replace(self::LOYALTY_CARDS, '_', $normalized)) === 1;
    }

    private static function isKept($name)
    {
        return preg_match(self::KEPT_NAME, (string) $name) === 1;
    }

    private static function normalize($name)
    {
        $text = (string) preg_replace('/\xCC[\x80-\xBF]|\xCD[\x80-\xAF]/', '', strtr((string) $name, self::ACCENTS));
        $text = (string) preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z])([A-Z][a-z])/'], '$1_$2', $text);

        $text = '_' . trim((string) preg_replace('/[^a-z0-9\x80-\xff]+/', '_', strtolower($text)), '_') . '_';

        return (string) preg_replace(self::HARMLESS, '', $text);
    }

    private static function cleanText($text, $path, $scope, $depth)
    {
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:[aOsC]:\d+:|[\[{]|"[\s\S]*"\s*$)/', $text) !== 1) {
            if ($scope === self::SCOPE_CATALOG) {
                return $text;
            }
            $masked = self::maskText($text, self::isPayment($text, $path));

            return $masked !== $text && trim($masked) === self::MASK ? null : $masked;
        }
        if ($depth >= self::MAX_DEPTH || strlen($text) > self::MAX_STRUCTURE_BYTES) {
            return null;
        }
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*[aOsC]:\d+:/', $text) === 1) {
            return self::cleanSerialized($text, $path, $scope, $depth);
        }

        return self::cleanJson($text, $path, $scope, $depth);
    }

    private static function cleanJson($text, $path, $scope, $depth)
    {
        $decoded = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $text), false, 64, JSON_BIGINT_AS_STRING);
        if ($decoded === null) {
            return self::cleanBroken($text, $path, $scope);
        }
        if (self::isForbiddenPair($decoded, $path, $scope)) {
            return null;
        }
        $changed = false;
        $clean = self::cleanNode($decoded, $path, $scope, $depth, $changed);
        if (!$changed) {
            return $text;
        }
        if ($clean === null) {
            return null;
        }
        $encoded = json_encode($clean, self::JSON_FLAGS);

        return is_string($encoded) ? $encoded : null;
    }

    /**
     * A value that cannot be read back is kept only when none of its texts looks like a private name.
     */
    private static function cleanBroken($text, $path, $scope)
    {
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:\{\s*["\'&]|\[\s*[\[{"\'&]|"|[aOsC]:\d+:)/', $text) !== 1) {
            return self::maskBroken($text, $path, $scope);
        }
        $readable = (string) preg_replace_callback('/\\\\u00[c-f][0-9a-f]/i', function ($match) {
            return (string) json_decode('"' . $match[0] . '"');
        }, str_replace(['&quot;', '&#34;', '&#034;'], '"', $text));
        preg_match_all('/"(?:\x00[^\x00"]*\x00)?([^"]{1,80})"/', $readable, $names);
        preg_match_all('/[a-z0-9_\x80-\xff-]{2,80}/i', $readable, $words);
        foreach (array_unique(array_merge($names[1], $words[0])) as $name) {
            if ($name !== '' && self::isForbidden($path . '_', $name, $scope)) {
                return null;
            }
        }
        if (preg_match('/[;{]S:\d+:/', $text) === 1) {
            return null;
        }

        return self::maskBroken($text, $path, $scope);
    }

    private static function maskBroken($text, $path, $scope)
    {
        if ($scope === self::SCOPE_CATALOG) {
            return $text;
        }
        $isPayment = self::isPayment($text, $path);
        $masked = self::maskText($text, $isPayment);
        $parts = preg_split('/(\\\\(?:u[0-9a-f]{4}|.))/i', $masked, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return null;
        }
        foreach ($parts as $index => $part) {
            $parts[$index] = self::maskText($part, $isPayment);
        }

        return implode('', $parts);
    }

    private static function cleanSerialized($text, $path, $scope, $depth)
    {
        $source = (string) preg_replace('/^(?:\xEF\xBB\xBF)?\s*/', '', $text);
        $offset = 0;
        $changed = false;
        $clean = self::rewriteSerialized($source, $offset, $path, $scope, $depth, $changed);
        if ($clean === false || trim(substr($source, $offset)) !== '') {
            return self::cleanBroken($text, $path, $scope);
        }
        if (!$changed) {
            return $text;
        }

        return $clean === null || preg_match('/[;{][rR]:\d+;/', $source) === 1 ? null : $clean;
    }

    /**
     * Copies one serialized value without its private entries: null when private, false when unreadable.
     */
    private static function rewriteSerialized($text, &$offset, $path, $scope, $depth, &$changed)
    {
        if (preg_match('/\G(?:N|[bidrR]:[^;:{}"]{1,40}|E:\d+:"[^"]{1,200}");/', $text, $match, 0, $offset) === 1) {
            $offset += strlen($match[0]);
            if ($scope !== self::SCOPE_CATALOG && self::isCardField(substr($match[0], 2, -1), $path)) {
                $changed = true;

                return 'N;';
            }

            return $match[0];
        }
        $string = self::readString($text, $offset);
        if ($string !== null) {
            $clean = self::cleanText($string, $path, $scope, $depth + 1);
            $changed = $changed || $clean !== $string;

            return $clean === null ? 'N;' : self::writeString($clean);
        }
        $header = '/\G(a|O:\d+:"[^"]{1,200}"):(\d+):\{/';
        if ($depth >= self::MAX_DEPTH || preg_match($header, $text, $match, 0, $offset) !== 1) {
            return false;
        }
        $offset += strlen($match[0]);
        $kept = [];
        $scalars = [];
        for ($index = 0; $index < (int) $match[2]; ++$index) {
            $entry = self::rewriteEntry($text, $offset, $path, $scope, $depth, $changed, $scalars);
            if ($entry === false) {
                return false;
            }
            if ($entry !== null) {
                $kept[] = $entry;
            }
        }
        if (substr($text, $offset, 1) !== '}') {
            return false;
        }
        ++$offset;
        if (self::isForbiddenPair($scalars, $path, $scope)) {
            $changed = true;

            return null;
        }

        return $match[1] . ':' . count($kept) . ':{' . implode('', $kept) . '}';
    }

    private static function rewriteEntry($text, &$offset, $path, $scope, $depth, &$changed, &$scalars)
    {
        $name = '';
        $key = self::readString($text, $offset);
        if ($key !== null) {
            $name = (string) preg_replace('/^\x00[^\x00]*\x00/', '', $key);
            $written = self::writeString($key);
        } elseif (preg_match('/\Gi:(-?\d{1,20});/', $text, $match, 0, $offset) === 1) {
            $offset += strlen($match[0]);
            $written = $match[0];
        } else {
            return false;
        }
        $peek = $offset;
        $scalar = self::readString($text, $peek);
        if ($scalar === null) {
            $scalar = preg_match('/\Gi:(\d{1,19});/', $text, $match, 0, $offset) === 1 ? $match[1] : 0;
        }
        $scalars[$name === '' ? count($scalars) : $name] = $scalar;
        $childPath = self::childPath($path, $name);
        $clean = self::rewriteSerialized($text, $offset, $childPath, $scope, $depth + 1, $changed);
        if ($clean === false) {
            return false;
        }
        if ($clean === null || ($name !== '' && self::isForbiddenEntry($path . '_', $name, $scope))) {
            $changed = true;

            return null;
        }

        return $written . $clean;
    }

    private static function childPath($path, $name)
    {
        return $name === '' ? $path : substr($path . '_' . $name, -self::MAX_CACHED_BYTES);
    }

    private static function readString($text, &$offset)
    {
        if (preg_match('/\Gs:(\d{1,9}):"/', $text, $match, 0, $offset) !== 1) {
            return null;
        }
        $start = $offset + strlen($match[0]);
        $length = (int) $match[1];
        if (substr($text, $start + $length, 2) !== '";') {
            return null;
        }
        $offset = $start + $length + 2;

        return (string) substr($text, $start, $length);
    }

    private static function writeString($value)
    {
        return 's:' . strlen($value) . ':"' . $value . '";';
    }

    private static function cleanNode($node, $path, $scope, $depth, &$changed)
    {
        if (is_string($node)) {
            $clean = self::cleanText($node, $path, $scope, $depth + 1);
            $changed = $changed || $clean !== $node;

            return $clean;
        }
        if (!is_array($node) && !is_object($node)) {
            if (!is_int($node) || $scope === self::SCOPE_CATALOG || !self::isCardField((string) $node, $path)) {
                return $node;
            }
            $changed = true;

            return null;
        }
        if ($depth >= self::MAX_DEPTH) {
            $changed = true;

            return null;
        }
        $kept = [];
        foreach ((array) $node as $key => $child) {
            $name = is_int($key) ? '' : (string) $key;
            $isPrivate = $name !== '' && self::isForbiddenEntry($path . '_', $name, $scope);
            if ($isPrivate || self::isForbiddenPair($child, $path, $scope)) {
                $changed = true;
                continue;
            }
            $childPath = self::childPath($path, $name);
            $kept[$key] = self::cleanNode($child, $childPath, $scope, $depth + 1, $changed);
        }

        return is_object($node) ? (object) $kept : array_values($kept);
    }

    /**
     * A name next to its value: key and value, label and answer, or a list of two texts.
     */
    private static function isForbiddenPair($node, $path, $scope)
    {
        if (!is_array($node) && !is_object($node)) {
            return false;
        }
        $pair = (array) $node;
        $isList = count($pair) === 2 && isset($pair[0], $pair[1]) && is_string($pair[0]) && is_scalar($pair[1])
            && (preg_match('/\d/', (string) $pair[1]) === 1 || preg_match('/^[a-z]+_[a-z_]+$/i', $pair[0]) === 1);
        if (!$isList && !array_intersect_key(array_flip(self::PAIR_VALUES), $pair)) {
            return false;
        }
        $fields = array_merge(self::PAIR_VALUES, [1]);
        foreach (self::PAIR_NAMES as $field) {
            if (!isset($pair[$field]) || !is_string($pair[$field]) || strlen($pair[$field]) > 80) {
                continue;
            }
            $label = $pair[$field];
            $isName = preg_match($field === 'code' ? '/^[a-z_]+$/' : '/^\S+$/', $label) === 1;
            if (!$isName && $field === 'code') {
                continue;
            }
            if (self::isForbidden($path . '_', $label, $isName ? $scope : self::pairScope($scope))) {
                return true;
            }
            foreach ($fields as $key) {
                if ($scope !== self::SCOPE_CATALOG && isset($pair[$key]) && is_scalar($pair[$key])
                    && self::isCardField((string) $pair[$key], $path . '_' . $label)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function pairScope($scope)
    {
        return $scope === self::SCOPE_PERSON ? self::SCOPE_LABEL : $scope;
    }

    private static function isPayment($text, $path)
    {
        if (preg_match(self::PAYMENT_TEXT, $text) === 1) {
            return true;
        }

        return preg_match('/\d{4}/', $text) === 1 && self::isCardName($path);
    }

    private static function isCardName($path)
    {
        $name = (string) preg_replace(self::LOYALTY_CARDS, '_', self::normalize($path));

        return preg_match(self::CARD_FIELD, $name) === 1;
    }

    private static function isCardField($text, $path)
    {
        return preg_match('/(?:\d\D{0,3}){14}/', $text) === 1 && self::isCardName($path)
            && self::maskCards($text, true) !== $text;
    }

    private static function maskText($value, $loose)
    {
        if (!is_string($value) || strlen($value) < 8) {
            return $value;
        }
        $parts = preg_split(self::OPAQUE, $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return $value;
        }
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0 && strlen($part) >= 15) {
                $parts[$index] = self::maskCards(self::maskIbans($part, $loose), $loose);
            }
        }
        $masked = preg_replace(self::TEXT_SECRETS, '$1' . self::MASK, implode('', $parts));

        return is_string($masked) ? $masked : $value;
    }

    private static function maskCards($text, $loose)
    {
        $gap = $loose ? self::SEPARATOR . '?' : '([ -])';
        $same = $loose ? $gap : '\1';
        $last = $loose ? $gap : '\2';
        $edge = $loose ? '[A-Za-z0-9]' : '[A-Za-z0-9-]';
        $pattern = '/(?<!' . $edge . ')(?:[2-6]\d{3}' . $gap . '\d{4}' . $same . '\d{4}' . $same . '\d{4}'
            . '|3[47]\d\d' . $gap . '\d{6}' . $last . '\d{5}|3[068]\d\d[ -]\d{6}[ -]\d{4})(?!' . $edge . ')/';
        $masked = preg_replace_callback($pattern, function ($match) {
            return self::isCardNumber((string) preg_replace('/\D/', '', $match[0])) ? self::MASK : $match[0];
        }, $text);

        return is_string($masked) ? $masked : $text;
    }

    private static function maskIbans($text, $loose)
    {
        $start = $loose ? '(?:(?<![A-Za-z0-9])|(?<=iban|rib|compte))' : '(?<![A-Za-z0-9_\/-])';
        $gap = $loose ? self::SEPARATOR . '{0,3}' : '\s?';
        if (!preg_match_all('/' . $start . '[a-z]{2}' . $gap . '\d{2}/i', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return $text;
        }
        foreach (array_reverse($matches[0]) as $match) {
            $length = self::ibanLengthAt($text, $match[1], $loose);
            if ($length > 0) {
                $text = substr($text, 0, $match[1]) . self::MASK . substr($text, $match[1] + $length);
            }
        }

        return $text;
    }

    private static function ibanLengthAt($text, $offset, $loose)
    {
        if (self::$ibanLengths === null) {
            self::$ibanLengths = [];
            foreach (str_split(self::IBAN_LENGTHS, 4) as $entry) {
                self::$ibanLengths[substr($entry, 0, 2)] = (int) substr($entry, 2);
            }
        }
        $country = strtoupper(substr($text, $offset, 2));
        if (!isset(self::$ibanLengths[$country])) {
            return 0;
        }
        $size = self::$ibanLengths[$country] - 2;
        $body = '(?:' . self::SEPARATOR . '{0,3}[A-Za-z0-9]){' . $size . '}(?!\d)';
        if (!$loose) {
            $body = '(?:(?:(?:\s|\xC2\xA0|\xE2\x80[\x80-\x8A\xAF])?[A-Za-z0-9]){' . $size . '}'
                . '|\d\d(?:[.-][A-Za-z0-9]{4}){' . (int) (($size - 2) / 4) . '}(?:[.-][A-Za-z0-9]{1,3})?)'
                . '(?![A-Za-z0-9_-])';
        }
        if (preg_match('/\G[A-Za-z]{2}' . $body . '/', $text, $match, 0, $offset) !== 1) {
            return 0;
        }
        $compact = strtoupper((string) preg_replace('/&nbsp;|[^A-Za-z0-9]/', '', $match[0]));
        if (strlen($compact) !== $size + 2 || preg_match(self::IBAN_SHAPE, $compact) !== 1) {
            return 0;
        }
        $rest = 0;
        foreach (str_split(substr($compact, 4) . substr($compact, 0, 4)) as $char) {
            $digit = ctype_digit($char) ? (int) $char : ord($char) - 55;
            $rest = ($rest * ($digit > 9 ? 100 : 10) + $digit) % 97;
        }

        return $rest === 1 ? strlen($match[0]) : 0;
    }

    private static function isCardNumber($digits)
    {
        $issuers = '/^(?:4\d{15}|5[1-5]\d{14}|2[2-7]\d{14}|3[47]\d{13}|3(?:0[0-5]|[68]\d)\d{11}'
            . '|35(?:2[89]|[3-8]\d)\d{12}|6(?:011|2\d\d|4[4-9]\d|5\d\d)\d{12})$/';
        if (preg_match($issuers, $digits) !== 1) {
            return false;
        }
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $index => $digit) {
            $number = (int) $digit * ($index % 2 === 1 ? 2 : 1);
            $sum += $number > 9 ? $number - 9 : $number;
        }

        return $sum % 10 === 0;
    }
}
