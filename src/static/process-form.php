<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// Wczytaj konfigurację (opcjonalnie – jeśli plik istnieje)
$configPath = __DIR__ . '/config.php';
$config = file_exists($configPath) ? require $configPath : [];

function json_response(string $status, string $message, array $extra = []): void {
    echo json_encode(array_merge([
        'status' => $status,
        'message' => $message
    ], $extra));
    exit;
}

// =====================================================================
// Ochrona przed botami (honeypot, czas wypełniania, limit z jednego IP)
// Odrzucone próby są zapisywane w form-guard/blocked.log (katalog
// tworzy się sam i jest zablokowany dla przeglądarek przez .htaccess).
// =====================================================================
const GUARD_MIN_SECONDS   = 5;   // człowiek nie wypełni tego formularza szybciej
const GUARD_MAX_PER_HOUR  = 3;   // przyjętych zgłoszeń z jednego IP na godzinę
const GUARD_MAX_PER_DAY   = 6;   // … i na dobę
const GUARD_MAX_FILES     = 16;
const GUARD_MAX_TEXT      = 5000; // znaków w polu tekstowym

function guard_dir(): ?string {
    $dir = __DIR__ . '/form-guard';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return null;
    }
    $htaccess = $dir . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n  Order Allow,Deny\n  Deny from all\n</IfModule>\n");
    }
    return is_writable($dir) ? $dir : null;
}

function guard_log(string $reason): void {
    $dir = guard_dir();
    if ($dir === null) {
        return;
    }
    $file = $dir . '/blocked.log';
    if (@filesize($file) > 512 * 1024) {
        @rename($file, $file . '.1');
    }
    $ua = str_replace(["\r", "\n", "\t"], ' ', (string)($_SERVER['HTTP_USER_AGENT'] ?? '-'));
    $line = sprintf("%s\t%s\t%s\t%s\n", date('Y-m-d H:i:s'), $_SERVER['REMOTE_ADDR'] ?? '-', $reason, substr($ua, 0, 200));
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/** Bot dostaje „sukces”, żeby nie wiedział, że został odfiltrowany — mail nie jest wysyłany. */
function guard_reject_silently(string $reason, string $successMessage): void {
    guard_log($reason);
    json_response('success', $successMessage);
}

/** Zwraca true, jeśli IP przekroczyło limit; w przeciwnym razie zapisuje to zgłoszenie. */
function guard_rate_limited(): bool {
    $dir = guard_dir();
    if ($dir === null) {
        return false; // brak zapisu = nie blokujemy prawdziwych pacjentów
    }
    $fp = @fopen($dir . '/rate.json', 'c+');
    if (!$fp) {
        return false;
    }
    flock($fp, LOCK_EX);
    $data = json_decode((string)stream_get_contents($fp), true);
    $data = is_array($data) ? $data : [];
    $now = time();

    foreach ($data as $k => $times) {
        $data[$k] = array_values(array_filter((array)$times, function ($t) use ($now) { return $t > $now - 86400; }));
        if (!$data[$k]) {
            unset($data[$k]);
        }
    }

    $key = hash('sha256', 'artisan-form|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    $times = $data[$key] ?? [];
    $lastHour = count(array_filter($times, function ($t) use ($now) { return $t > $now - 3600; }));
    $limited = $lastHour >= GUARD_MAX_PER_HOUR || count($times) >= GUARD_MAX_PER_DAY;

    if (!$limited) {
        $times[] = $now;
        $data[$key] = $times;
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string)json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $limited;
}

/** Usuwa znaki nowej linii i cudzysłowy — wartości trafiają do nagłówków maila. */
function header_safe(string $value): string {
    return trim(str_replace(["\r", "\n", '"', "\0"], ' ', $value));
}

function processUploadedFiles(): array {
    $uploadedFiles = [];
    $uploadDir = __DIR__ . '/uploads/';

    // Utwórz katalog uploads jeśli nie istnieje
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    // Rozszerzenie wynika z faktycznej zawartości pliku, nie z nazwy podanej przez przeglądarkę
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    if (!empty($_FILES)) {
        foreach ($_FILES as $inputName => $file) {
            if (count($uploadedFiles) >= GUARD_MAX_FILES) {
                break;
            }
            if (!is_array($file) || is_array($file['error'])) {
                continue; // pomiń tablice plików (formularz ich nie wysyła)
            }
            if ($file['error'] === UPLOAD_ERR_OK) {
                // Sprawdź rozmiar pliku (8MB max)
                if ($file['size'] > 8 * 1024 * 1024) {
                    continue; // Pomiń zbyt duże pliki
                }

                // Sprawdź typ pliku po zawartości
                $imageInfo = @getimagesize($file['tmp_name']);
                $mime = $imageInfo['mime'] ?? '';
                if (!isset($extensions[$mime])) {
                    continue; // Pomiń pliki, które nie są obrazami
                }

                // Wygeneruj bezpieczną nazwę pliku
                $inputName = preg_replace('/[^a-z0-9_]/i', '', (string)$inputName) ?: 'photo';
                $fileName = uniqid('photo_' . $inputName . '_', true) . '.' . $extensions[$mime];
                $filePath = $uploadDir . $fileName;

                if (move_uploaded_file($file['tmp_name'], $filePath)) {
                    $uploadedFiles[$inputName] = [
                        'original_name' => header_safe((string)$file['name']),
                        'saved_name' => $fileName,
                        'path' => $filePath,
                        'size' => $file['size']
                    ];
                }
            }
        }
    }
    
    return $uploadedFiles;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_response('error', 'Tylko POST');
}

$isEn = ($_POST['_lang'] ?? '') === 'en';
$t = function (string $pl, string $en) use ($isEn): string { return $isEn ? $en : $pl; };
$successMessage = $config['messages']['success'] ?? 'Formularz został wysłany pomyślnie!';
$str = function (string $key): string { return is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : ''; };

// --- 1. Pułapki na boty (odpowiadamy „sukcesem”, ale nic nie wysyłamy) ---
if ($str('website') !== '') {
    guard_reject_silently('honeypot', $successMessage);
}
// _elapsed ustawia skrypt strony; bot wysyłający POST bezpośrednio go nie ma
$elapsedMs = $str('_elapsed');
if ($elapsedMs === '' || !ctype_digit($elapsedMs)) {
    guard_reject_silently('no-js-token', $successMessage);
}
if ((int)$elapsedMs < GUARD_MIN_SECONDS * 1000) {
    guard_reject_silently('too-fast ' . $elapsedMs . 'ms', $successMessage);
}

// --- 2. Walidacja po stronie serwera (te same reguły co w formularzu) ---
$name  = $str('name');
$email = $str('email');
$errors = [];

if ($name === '' || mb_strlen($name) > 100) {
    $errors[] = $t('Podaj imię i nazwisko', 'Please enter your name');
}
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = $t('Podaj prawidłowy adres e-mail', 'Please enter a valid e-mail address');
}

$allowedProcedures = array_keys($config['procedures'] ?? []) ?: ['deep-plane-facelift', 'upper-eyelid', 'lower-eyelid', 'nose-correction', 'ear-correction', 'other'];
$postedProcedures = isset($_POST['procedures']) && is_array($_POST['procedures']) ? $_POST['procedures'] : [];
if (!$postedProcedures || array_diff(array_map('strval', $postedProcedures), $allowedProcedures)) {
    $errors[] = $t('Wybierz zabieg', 'Please choose a treatment');
}

$allowedDoctors = array_keys($config['doctors'] ?? []) ?: ['dr-witwicki', 'dr-mazurek', 'dr-pietruski', 'dr-jonczyk', 'any-specialist'];
if (!in_array($str('doctor'), $allowedDoctors, true)) {
    $errors[] = $t('Wybierz specjalistę', 'Please choose a specialist');
}

$ageRaw = $str('age');
$minAge = (int)($config['validation']['min_age'] ?? 18);
$maxAge = (int)($config['validation']['max_age'] ?? 120);
if (!ctype_digit($ageRaw) || (int)$ageRaw < $minAge || (int)$ageRaw > $maxAge) {
    $errors[] = $t("Podaj wiek ({$minAge}–{$maxAge})", "Please enter your age ({$minAge}–{$maxAge})");
}

foreach (['previous_procedures', 'chronic_diseases', 'medications'] as $yesNo) {
    if (!in_array($str($yesNo), ['yes', 'no'], true)) {
        $errors[] = $t('Odpowiedz na wszystkie pytania oznaczone *', 'Please answer all questions marked *');
        break;
    }
}

$terms = isset($_POST['terms']) && is_array($_POST['terms']) ? array_map('strval', $_POST['terms']) : [];
if (array_diff(['adult', 'regulations', 'privacy'], $terms)) {
    $errors[] = $t('Zaakceptuj wszystkie wymagane zgody', 'Please accept all required consents');
}

foreach (['expectations', 'previous_procedures_details', 'medications_details', 'additional_comments', 'other_procedure', 'phone'] as $field) {
    if (mb_strlen($str($field)) > GUARD_MAX_TEXT) {
        $errors[] = $t('Jedno z pól jest za długie', 'One of the fields is too long');
        break;
    }
}

if ($errors) {
    guard_log('invalid: ' . implode('; ', $errors));
    json_response('error', $t('Popraw formularz', 'Please correct the form'), ['errors' => $errors]);
}

// --- 3. Limit zgłoszeń z jednego adresu IP ---
if (guard_rate_limited()) {
    guard_log('rate-limit');
    json_response('error', $t(
        'Wysłano już kilka zgłoszeń z tego urządzenia. Spróbuj później lub zadzwoń do nas.',
        'Several requests have already been sent from this device. Please try again later or call us.'
    ));
}

if (!function_exists('mail')) {
    json_response('error', 'Funkcja mail() niedostępna');
}

// Pliki zapisujemy dopiero po przejściu walidacji
$uploadedFiles = processUploadedFiles();

$phone = $str('phone');
$phone = $phone !== '' ? $phone : 'Nie podano';

// Mapowanie zabiegów jeśli dostępna konfiguracja
$rawProcedures = isset($_POST['procedures']) && is_array($_POST['procedures']) ? $_POST['procedures'] : [];
$mappedProcedures = [];
if (!empty($rawProcedures)) {
    foreach ($rawProcedures as $p) {
        $pClean = htmlspecialchars(trim((string)$p), ENT_QUOTES, 'UTF-8');
        if (!empty($config['procedures'][$pClean])) {
            $mappedProcedures[] = $config['procedures'][$pClean];
        } else {
            $mappedProcedures[] = $pClean; // fallback – surowa wartość
        }
    }
}

// Mapowanie lekarza
$doctorRaw = $str('doctor');
$doctorLabel = $doctorRaw !== '' && !empty($config['doctors'][$doctorRaw])
    ? $config['doctors'][$doctorRaw]
    : ($doctorRaw !== '' ? htmlspecialchars($doctorRaw, ENT_QUOTES, 'UTF-8') : 'Nie wybrano');

$safeName  = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
$safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
$safePhone = htmlspecialchars($phone, ENT_QUOTES, 'UTF-8');

$to = trim($config['email']['to'] ?? 'klinika@artisanclinic.pl');
$subjectPrefix = $config['email']['subject_prefix'] ?? 'Konsultacja online - ';
$subject = header_safe($subjectPrefix . $name);

$age = $str('age');
$expectations = $str('expectations');
$previous_procedures = $str('previous_procedures');
$previous_procedures_details = $str('previous_procedures_details');
$chronic_diseases = $str('chronic_diseases');
$medications = $str('medications');
$medications_details = $str('medications_details');
$additional_comments = $str('additional_comments');
$other_procedure = $str('other_procedure');

$messageLines = [];
$messageLines[] = 'Nowe zgłoszenie konsultacji online';
$messageLines[] = '';
$messageLines[] = 'DANE OSOBOWE:';
$messageLines[] = 'Imię: ' . $safeName;
$messageLines[] = 'Email: ' . $safeEmail;
$messageLines[] = 'Telefon: ' . $safePhone;
$messageLines[] = 'Wiek: ' . ($age !== '' ? htmlspecialchars($age, ENT_QUOTES, 'UTF-8') : 'Nie podano');
$messageLines[] = 'Data: ' . date('Y-m-d H:i:s');
$messageLines[] = 'IP: ' . ($_SERVER['REMOTE_ADDR'] ?? '');

if ($mappedProcedures) {
    $messageLines[] = '';
    $messageLines[] = 'WYBRANE ZABIEGI:';
    foreach ($mappedProcedures as $mp) {
        $messageLines[] = '- ' . $mp;
    }
}

if ($other_procedure !== '') {
    $messageLines[] = '';
    $messageLines[] = 'OPIS INNEGO ZABIEGU:';
    $messageLines[] = htmlspecialchars($other_procedure, ENT_QUOTES, 'UTF-8');
}

if ($doctorLabel) {
    $messageLines[] = '';
    $messageLines[] = 'WYBRANY LEKARZ: ' . $doctorLabel;
}

if ($expectations !== '') {
    $messageLines[] = '';
    $messageLines[] = 'OCZEKIWANIA PO ZABIEGU:';
    $messageLines[] = htmlspecialchars($expectations, ENT_QUOTES, 'UTF-8');
}

$messageLines[] = '';
$messageLines[] = 'HISTORIA MEDYCZNA:';
$messageLines[] = 'Poprzednie zabiegi: ' . ($previous_procedures !== '' ? htmlspecialchars($previous_procedures, ENT_QUOTES, 'UTF-8') : 'Nie podano');
if ($previous_procedures_details !== '') {
    $messageLines[] = 'Szczegóły poprzednich zabiegów: ' . htmlspecialchars($previous_procedures_details, ENT_QUOTES, 'UTF-8');
}
$messageLines[] = 'Choroby przewlekłe: ' . ($chronic_diseases !== '' ? htmlspecialchars($chronic_diseases, ENT_QUOTES, 'UTF-8') : 'Nie podano');
$messageLines[] = 'Przyjmowane leki: ' . ($medications !== '' ? htmlspecialchars($medications, ENT_QUOTES, 'UTF-8') : 'Nie podano');
if ($medications_details !== '') {
    $messageLines[] = 'Szczegóły leków: ' . htmlspecialchars($medications_details, ENT_QUOTES, 'UTF-8');
}

if ($additional_comments !== '') {
    $messageLines[] = '';
    $messageLines[] = 'DODATKOWE UWAGI:';
    $messageLines[] = htmlspecialchars($additional_comments, ENT_QUOTES, 'UTF-8');
}

if (!empty($uploadedFiles)) {
    $messageLines[] = '';
    $messageLines[] = 'PRZESŁANE ZDJĘCIA:';
    foreach ($uploadedFiles as $inputName => $fileInfo) {
        $messageLines[] = '- ' . $fileInfo['original_name'] . ' (' . round($fileInfo['size'] / 1024, 2) . ' KB)';
        $messageLines[] = '  Zapisano jako: ' . $fileInfo['saved_name'];
    }
    $messageLines[] = '';
    $messageLines[] = 'Zdjęcia znajdują się w katalogu: ' . realpath(__DIR__ . '/uploads/');
}

$message = implode("\n", $messageLines) . "\n";

$fromEmail = $config['email']['from'] ?? 'noreply@artisanclinic.pl';
$fromName  = $config['email']['from_name'] ?? 'Artisan Clinic - Formularz Konsultacji';

// Jeśli są załączniki, wysyłamy email z załącznikami i wersją HTML
if (!empty($uploadedFiles)) {
    $success = sendEmailWithAttachments($to, $subject, $message, $fromEmail, $fromName, $safeEmail, $uploadedFiles, $messageLines);
} else {
    // Standardowy email bez załączników
    $headers = [];
    $headers[] = 'From: ' . sprintf('%s <%s>', $fromName, $fromEmail);
    $headers[] = 'Reply-To: ' . $safeEmail;
    $headers[] = 'Content-Type: text/plain; charset=UTF-8';
    $headers[] = 'X-Mailer: PHP/' . PHP_VERSION;
    $headersStr = implode("\r\n", $headers);
    
    $success = @mail($to, $subject, $message, $headersStr);
}

// Funkcje do obsługi emaili z załącznikami
function sendEmailWithAttachments($to, $subject, $message, $fromEmail, $fromName, $replyTo, $attachments, $messageLines) {
    $boundary = uniqid('boundary_', true);
    $boundaryAlt = uniqid('boundary_alt_', true);
    
    // Nagłówki
    $headers = [];
    $headers[] = 'From: ' . sprintf('%s <%s>', $fromName, $fromEmail);
    $headers[] = 'Reply-To: ' . $replyTo;
    $headers[] = 'MIME-Version: 1.0';
    $headers[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';
    $headers[] = 'X-Mailer: PHP/' . PHP_VERSION;
    $headersStr = implode("\r\n", $headers);
    
    // Treść emaila
    $body = '';
    
    // Główna część wiadomości (multipart/alternative dla HTML i tekst)
    $body .= '--' . $boundary . "\r\n";
    $body .= 'Content-Type: multipart/alternative; boundary="' . $boundaryAlt . '"' . "\r\n\r\n";
    
    // Wersja tekstowa
    $body .= '--' . $boundaryAlt . "\r\n";
    $body .= 'Content-Type: text/plain; charset=UTF-8' . "\r\n";
    $body .= 'Content-Transfer-Encoding: 8bit' . "\r\n\r\n";
    $body .= $message . "\r\n\r\n";
    
    // Wersja HTML z osadzonymi obrazami
    $body .= '--' . $boundaryAlt . "\r\n";
    $body .= 'Content-Type: text/html; charset=UTF-8' . "\r\n";
    $body .= 'Content-Transfer-Encoding: 8bit' . "\r\n\r\n";
    $body .= createHtmlMessage($messageLines, $attachments) . "\r\n\r\n";
    
    // Zamknij alternative boundary
    $body .= '--' . $boundaryAlt . '--' . "\r\n\r\n";
    
    // Załączniki
    foreach ($attachments as $inputName => $fileInfo) {
        if (file_exists($fileInfo['path'])) {
            $fileContent = file_get_contents($fileInfo['path']);
            $encodedContent = chunk_split(base64_encode($fileContent));
            
            // Określ MIME type na podstawie rozszerzenia
            $mimeType = getMimeType($fileInfo['original_name']);
            
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Type: ' . $mimeType . '; name="' . $fileInfo['original_name'] . '"' . "\r\n";
            $body .= 'Content-Transfer-Encoding: base64' . "\r\n";
            $body .= 'Content-Disposition: attachment; filename="' . $fileInfo['original_name'] . '"' . "\r\n";
            $body .= 'Content-ID: <' . $inputName . '>' . "\r\n\r\n";
            $body .= $encodedContent . "\r\n";
        }
    }
    
    // Zamknij główny boundary
    $body .= '--' . $boundary . '--' . "\r\n";
    
    return @mail($to, $subject, $body, $headersStr);
}

function createHtmlMessage($messageLines, $attachments) {
    $html = '<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
        .header { background: #8B5A3C; color: white; padding: 20px; text-align: center; }
        .content { padding: 20px; }
        .section { margin-bottom: 25px; }
        .section h3 { color: #8B5A3C; border-bottom: 2px solid #8B5A3C; padding-bottom: 5px; }
        .photos { display: flex; flex-wrap: wrap; gap: 15px; margin-top: 15px; }
        .photo { text-align: center; }
        .photo img { max-width: 200px; max-height: 200px; border: 1px solid #ddd; border-radius: 5px; }
        .photo p { margin: 5px 0; font-size: 12px; color: #666; }
        table { border-collapse: collapse; width: 100%; }
        td { padding: 8px; vertical-align: top; }
        .label { font-weight: bold; color: #8B5A3C; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Artisan Clinic - Konsultacja Online</h1>
    </div>
    <div class="content">';
    
    $currentSection = '';
    foreach ($messageLines as $line) {
        if (strpos($line, ':') !== false && strpos($line, 'DANE OSOBOWE:') !== false) {
            $html .= '<div class="section"><h3>Dane Osobowe</h3><table>';
            $currentSection = 'personal';
        } elseif (strpos($line, 'WYBRANE ZABIEGI:') !== false) {
            if ($currentSection == 'personal') $html .= '</table></div>';
            $html .= '<div class="section"><h3>Wybrane Zabiegi</h3><ul>';
            $currentSection = 'procedures';
        } elseif (strpos($line, 'WYBRANY LEKARZ:') !== false) {
            if ($currentSection == 'procedures') $html .= '</ul></div>';
            $doctorName = trim(str_replace('WYBRANY LEKARZ:', '', $line));
            $html .= '<div class="section"><h3>Wybrany Lekarz</h3>';
            if ($doctorName !== '') {
                $html .= '<p>' . htmlspecialchars($doctorName) . '</p>';
            }
            $currentSection = 'doctor';
        } elseif (strpos($line, 'HISTORIA MEDYCZNA:') !== false) {
            $html .= '</div><div class="section"><h3>Historia Medyczna</h3><table>';
            $currentSection = 'medical';
        } elseif (strpos($line, 'OCZEKIWANIA PO ZABIEGU:') !== false) {
            $html .= '<div class="section"><h3>Oczekiwania po zabiegu</h3>';
            $currentSection = 'expectations';
        } elseif (strpos($line, 'OPIS INNEGO ZABIEGU:') !== false) {
            $html .= '<div class="section"><h3>Opis innego zabiegu</h3>';
            $currentSection = 'other_procedure';
        } elseif (strpos($line, 'DODATKOWE UWAGI:') !== false) {
            if ($currentSection == 'medical') $html .= '</table></div>';
            $html .= '<div class="section"><h3>Dodatkowe uwagi</h3>';
            $currentSection = 'comments';
        } elseif (strpos($line, 'PRZESŁANE ZDJĘCIA:') !== false) {
            $html .= '</div><div class="section"><h3>Przesłane Zdjęcia</h3>';
            $currentSection = 'photos';
        } elseif (!empty(trim($line))) {
            if ($currentSection == 'personal' && strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                $html .= '<tr><td class="label">' . trim($parts[0]) . ':</td><td>' . trim($parts[1]) . '</td></tr>';
            } elseif ($currentSection == 'procedures' && strpos($line, '- ') === 0) {
                $html .= '<li>' . substr($line, 2) . '</li>';
            } elseif ($currentSection == 'doctor') {
                $html .= '<p>' . htmlspecialchars($line) . '</p>';
            } elseif ($currentSection == 'medical' && strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                $html .= '<tr><td class="label">' . trim($parts[0]) . ':</td><td>' . trim($parts[1]) . '</td></tr>';
            } elseif ($currentSection == 'expectations' || $currentSection == 'other_procedure' || $currentSection == 'comments') {
                $html .= '<p>' . nl2br(htmlspecialchars($line)) . '</p>';
            }
        }
    }
    
    // Zamknij ostatnią sekcję
    if ($currentSection == 'personal' || $currentSection == 'medical') {
        $html .= '</table></div>';
    } elseif ($currentSection == 'procedures') {
        $html .= '</ul></div>';
    } else {
        $html .= '</div>';
    }
    
    // Dodaj zdjęcia jako osadzone obrazy
    if (!empty($attachments)) {
        $html .= '<div class="section"><h3>Załączone Zdjęcia</h3><div class="photos">';
        foreach ($attachments as $inputName => $fileInfo) {
            $html .= '<div class="photo">';
            $html .= '<img src="cid:' . $inputName . '" alt="' . htmlspecialchars($fileInfo['original_name']) . '">';
            $html .= '<p>' . htmlspecialchars($fileInfo['original_name']) . '</p>';
            $html .= '<p>(' . round($fileInfo['size'] / 1024, 2) . ' KB)</p>';
            $html .= '</div>';
        }
        $html .= '</div></div>';
    }
    
    $html .= '
    </div>
</body>
</html>';
    
    return $html;
}

function getMimeType($filename) {
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $mimeTypes = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'tiff' => 'image/tiff',
        'tif' => 'image/tiff'
    ];
    
    return $mimeTypes[$extension] ?? 'application/octet-stream';
}

if ($success) {
    json_response('success', $config['messages']['success'] ?? 'Formularz został wysłany pomyślnie!');
}

json_response('error', 'Błąd wysyłania emaila');
