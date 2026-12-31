<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Xlsx.php';

/**
 * Rauchmelderprüfung
 *
 * @author Zerfasm
 *
 * Protokolliert Rauchmelder-Prüfungen per Knopfdruck, erinnert jährlich an die
 * nächste Prüfung und rechtzeitig an den Austausch.
 */
class Rauchmelderpruefung extends IPSModule
{
    private const MAX_ENTRIES = 2000;    // Schutz vor Überfüllen durch massenhafte Eingaben
    private const MIN_TIME = 946681200;  // 01.01.2000, ältere Prüfungen sind Tippfehler
    private const RESULTS = ['ok', 'defect'];
    private const ROLES = ['Eigentümer', 'Mieter'];
    private const POINTS = ['Öffnungen & 50 cm frei', 'Keine Schäden / entstaubt', 'Prüftaste / Signal OK'];
    private const SOON_DAYS = 30;        // „Bald fällig“ in der Kachel
    private const DOUBLE_TAP = 60;       // Sekunden, in denen ein zweiter Druck ignoriert wird
    private const DAILY_HOUR = 9;        // tägliche Kontrolle, nicht nachts, damit kein Push weckt
    private const LOG_MODULE = '{2981929E-BBF8-489C-B1CC-B9063CF10CF4}'; // Meldeprotokoll IP-Symcon

    // ------------------------------------------------------------------
    // Lebenszyklus
    // ------------------------------------------------------------------

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Detectors', '[]');
        $this->RegisterPropertyInteger('CheckMonths', 12);    // Abstand der Prüfungen
        $this->RegisterPropertyInteger('CheckLeadDays', 0);   // so viele Tage vorher erinnern
        $this->RegisterPropertyInteger('ReplaceLeadMonths', 3);
        $this->RegisterPropertyString('ProtocolLayout', 'columns'); // columns = Prüfungen nebeneinander, rows = untereinander
        $this->RegisterPropertyBoolean('SendMessages', true);
        $this->RegisterPropertyInteger('MessageInstanceID', 0);
        $this->RegisterPropertyString('MessageSeverity', 'WARNING');

        // Prüfungen: [{id, nr, t, floor, room, c, r, by}], bleiben in der Symcon-Sicherung enthalten
        $this->RegisterAttributeString('Log', '[]');
        // Zuletzt vergebene Nummer, damit gelöschte Einträge ihre Nummer nicht weitergeben
        $this->RegisterAttributeInteger('LastID', 0);
        // Offene Meldungen in der Meldezentrale: Schlüssel => Instanz-ID
        $this->RegisterAttributeString('Sent', '{}');

        $this->RegisterTimer('Daily', 0, 'RMP_Update($_IPS[\'TARGET\']);');

        // 2 = Kachel auch in der vergrößerten Ansicht, gibt es ab Symcon 9.1 (wie Meldezentrale)
        $this->SetVisualizationType(version_compare(IPS_GetKernelVersion(), '9.1', '>=') ? 2 : 1);
    }

    /** Instanz gelöscht: ihre offenen Meldungen in der Meldezentrale beenden. Destroy() läuft auch beim Neuladen des Moduls. */
    public function Destroy()
    {
        if (IPS_GetKernelRunlevel() === KR_READY && !IPS_InstanceExists($this->InstanceID) && function_exists('MZS_ClearState')) {
            $prefix = 'USER:RAUCHMELDER:' . $this->InstanceID . ':';
            foreach (IPS_GetInstanceListByModuleID(self::LOG_MODULE) as $target) {
                try {
                    $open = array_merge(json_decode((string) @MZS_GetActive($target), true) ?: [], json_decode((string) @MZS_GetDismissed($target), true) ?: []);
                    foreach ($open as $m) {
                        if (strpos((string) ($m['key'] ?? ''), $prefix) === 0) {
                            @MZS_ClearState($target, substr($m['key'], 5), '');
                        }
                    }
                } catch (Throwable $e) {
                    // Meldezentrale nicht bereit: Löschen der Instanz darf daran nicht scheitern
                }
            }
        }
        parent::Destroy();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $this->RegisterVariableInteger('ChecksDue', 'Prüfungen fällig', '', 1);
        $this->RegisterVariableInteger('ReplacementsDue', 'Austausch fällig', '', 2);
        $this->RegisterVariableInteger('Defects', 'Mängel', '', 3);
        $this->RegisterVariableString('Reminder', 'Erinnerung', '', 4);

        $errors = [];
        $count = count($this->GetDetectors($errors));
        $this->SetSummary($count . ' Rauchmelder');
        if ($errors) {
            $this->SetStatus(min($errors));
        } else {
            $this->SetStatus($count > 0 ? IS_ACTIVE : IS_INACTIVE);
        }

        $this->Update();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Check':
                [$number, $timestamp, $details] = $this->ParseTile(json_decode((string) $Value, true));
                $this->Store($number, $timestamp ?? $this->Now(), $timestamp === null, $details);
                break;
            case 'EditCheck':
                $data = json_decode((string) $Value, true);
                [$number, $timestamp, $details] = $this->ParseTile($data);
                if ($timestamp === null || !is_int($data['id'] ?? null)) {
                    throw new Exception('Unvollständige Prüfung');
                }
                $this->EditCheck($data['id'], $number, $timestamp, $details);
                break;
            case 'Export':
                if (!is_string($Value) || !preg_match('/^[a-z0-9-]{1,40}$/D', $Value)) {
                    throw new Exception('Ungültiger Export');
                }
                // geht an alle offenen Kacheln, gespeichert wird nur dort, wo der Knopf gedrückt wurde
                $this->UpdateVisualizationValue(json_encode(['export' => ['key' => $Value, 'name' => $this->ExportName(), 'data' => base64_encode($this->BuildExcel())]]));
                break;
            case 'DeleteCheck':
                $this->DeleteCheck((int) $Value);
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    // ------------------------------------------------------------------
    // Öffentliche Funktionen (RMP_*)
    // ------------------------------------------------------------------

    /** Prüfung mit aktuellem Datum und aktueller Uhrzeit eintragen. */
    public function Check(string $Number): bool
    {
        return $this->Store($Number, $this->Now(), true, []);
    }

    /** Prüfung mit einem früheren Zeitpunkt (Unix-Zeitstempel) nachtragen. */
    public function AddCheck(string $Number, int $Timestamp): bool
    {
        if ($Timestamp < self::MIN_TIME || $Timestamp > $this->Now()) {
            throw new Exception('Der Zeitpunkt der Prüfung muss zwischen 2000 und jetzt liegen');
        }
        return $this->Store($Number, $Timestamp, false, []);
    }

    /** Einen Eintrag aus dem Protokoll entfernen (Fehleingabe). */
    public function DeleteCheck(int $EntryID): bool
    {
        $deleted = $this->ChangeLog(function (array &$log) use ($EntryID) {
            $before = count($log);
            $log = array_values(array_filter($log, fn ($e) => $e['id'] !== $EntryID));
            return count($log) < $before;
        });
        $this->Update();
        return $deleted;
    }

    /** Alle Prüfungen dieser Instanz endgültig löschen. Exportierte Dateien und Sicherungen bleiben bestehen. */
    public function ClearLog(): string
    {
        $count = 0;
        $this->ChangeLog(function (array &$log) use (&$count) {
            $count = count($log);
            foreach ($log as $e) {
                $this->WriteAttributeInteger('LastID', max($this->ReadAttributeInteger('LastID'), $e['id']));
            }
            $log = [];
            return true;
        });
        $this->Update();
        return $count . ' Prüfungen gelöscht. Exportierte Excel-Dateien und Symcon-Sicherungen bleiben bestehen.';
    }

    /** Alle Prüfungen als JSON, neueste zuerst: id, nr, t (Unix-Zeit), floor, room
     *  und bei Prüfungen aus der Kachel c (drei Häkchen), r (ok, defect), by (Rolle). */
    public function GetLog(): string
    {
        return json_encode($this->ReadLog(), JSON_UNESCAPED_UNICODE);
    }

    /** Prüfprotokoll als Excel-Datei auf dem Symcon-Server ablegen. Rückgabe: Text mit dem Pfad */
    public function ExportExcel(): string
    {
        $dir = rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . 'Rauchmelderpruefung';
        $path = $dir . DIRECTORY_SEPARATOR . $this->ExportName();
        if ((!is_dir($dir) && !@mkdir($dir, 0750, true)) || @file_put_contents($path, $this->BuildExcel()) === false) {
            return 'Datei konnte nicht geschrieben werden: ' . $path;
        }
        @chmod($path, 0640); // nicht für alle Benutzer des Servers lesbar
        return 'Gespeichert: ' . $path;
    }

    /** Fälligkeiten berechnen, Variablen, Kachel und Meldezentrale aktualisieren. */
    public function Update(): string
    {
        $data = $this->BuildData();

        $lines = [];
        $messages = [];
        $checks = 0;
        $replacements = 0;
        $defects = 0;
        foreach ($data['detectors'] as $d) {
            $name = $this->DisplayName($d);
            if ($d['due'] <= $this->Day($this->Now())) {
                $checks++;
            }
            if ($d['defect']) {
                $defects++;
                $text = 'Rauchmelder ' . $name . ': Mangel bei der Prüfung am ' . $this->FormatDate($d['last']) . ', bitte beheben und erneut prüfen';
                $messages[$this->MessageKey('MANGEL', $d['nr'])] = $text;
                $lines[] = $text;
            }
            if ($d['remind']) {
                $text = 'Rauchmelder ' . $name . ' prüfen: '
                    . ($d['last'] === 0 ? 'noch keine Prüfung eingetragen' : 'nächste Prüfung fällig am ' . $this->FormatDate($d['due']));
                $messages[$this->MessageKey('PRUEFUNG', $d['nr'])] = $text;
                $lines[] = $text;
            }
            if ($d['replaceDue']) {
                $replacements++;
                $text = 'Rauchmelder ' . $name . ' austauschen: Austauschdatum ' . $this->FormatDate($d['replaceBy']);
                $messages[$this->MessageKey('AUSTAUSCH', $d['nr'])] = $text;
                $lines[] = $text;
            }
        }

        $reminder = $lines ? implode("\n", $lines) : 'Nichts fällig';
        $this->SetValue('ChecksDue', $checks);
        $this->SetValue('ReplacementsDue', $replacements);
        $this->SetValue('Defects', $defects);
        $this->SetValue('Reminder', $reminder);

        $this->UpdateVisualizationValue(json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->ScheduleDaily();
        $this->SyncMessages($messages);

        return $reminder;
    }

    public function GetVisualizationTile()
    {
        $json = json_encode($this->BuildData(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return file_get_contents(__DIR__ . '/module.html') . '<script>handleMessage(' . $json . ');</script>';
    }

    // ------------------------------------------------------------------
    // Protokoll
    // ------------------------------------------------------------------

    /** Prüft die Angaben aus der Kachel. Rückgabe: [Nummer, Zeitpunkt oder null = jetzt, Häkchen/Ergebnis/Rolle] */
    private function ParseTile($data): array
    {
        $checks = $data['c'] ?? null;
        if (!is_array($data) || !is_array($checks) || count($checks) !== 3 || !is_string($data['nr'] ?? null) || !is_string($data['t'] ?? '')
            || !in_array($data['r'] ?? '', self::RESULTS, true) || !in_array($data['by'] ?? '', self::ROLES, true)) {
            throw new Exception('Unvollständige Prüfung');
        }
        $checks = array_map(fn ($c) => $c === true, array_values($checks));
        if ($data['r'] === 'ok' && in_array(false, $checks, true)) {
            throw new Exception('OK ist nur möglich, wenn alle drei Punkte abgehakt sind');
        }
        $timestamp = null;
        if (($data['t'] ?? '') !== '') {
            $time = DateTime::createFromFormat('!Y-m-d\\TH:i', substr($data['t'], 0, 16));
            if ($time === false || $time->getTimestamp() < self::MIN_TIME || $time->getTimestamp() > $this->Now()) {
                throw new Exception('Ungültiger Zeitpunkt');
            }
            $timestamp = $time->getTimestamp();
        }
        return [$data['nr'], $timestamp, ['c' => $checks, 'r' => $data['r'], 'by' => $data['by']]];
    }

    /** Einen Eintrag berichtigen. Nummer, Raum und Geschoss bleiben, wie sie bei der Prüfung waren. */
    private function EditCheck(int $id, string $number, int $timestamp, array $details): void
    {
        $found = $this->ChangeLog(function (array &$log) use ($id, $number, $timestamp, $details) {
            foreach ($log as $i => $e) {
                if ($e['id'] !== $id || $e['nr'] !== $number) {
                    continue;
                }
                // Die Kachel kennt nur Minuten: unveränderte Zeit behält ihre Sekunden
                if (intdiv($e['t'], 60) !== intdiv($timestamp, 60)) {
                    $e['t'] = $timestamp;
                }
                $log[$i] = array_merge($e, $details);
                usort($log, fn ($a, $b) => [$b['t'], $b['id']] <=> [$a['t'], $a['id']]);
                return true;
            }
            return false;
        });
        $this->Update();
        if (!$found) {
            throw new Exception('Die Prüfung gibt es nicht mehr');
        }
    }

    private function Store(string $number, int $timestamp, bool $now, array $details): bool
    {
        $number = trim($number);
        $errors = [];
        $detector = null;
        foreach ($this->GetDetectors($errors) as $d) {
            if ($d['nr'] === $number) {
                $detector = $d;
            }
        }
        if ($detector === null) {
            throw new Exception('Rauchmelder nicht gefunden');
        }

        $stored = $this->ChangeLog(function (array &$log) use ($detector, $timestamp, $now, $details) {
            if (count($log) >= self::MAX_ENTRIES) {
                throw new Exception('Das Protokoll ist voll, bitte alte Einträge löschen');
            }
            $id = $this->ReadAttributeInteger('LastID');
            foreach ($log as $e) {
                $id = max($id, $e['id']);
                if ($e['nr'] !== $detector['nr']) {
                    continue;
                }
                $gap = abs($timestamp - $e['t']);
                $same = ($e['r'] ?? '') === ($details['r'] ?? '');
                if ($same && ($gap === 0 || ($now && $gap < self::DOUBLE_TAP))) {
                    return false;
                }
            }
            $this->WriteAttributeInteger('LastID', $id + 1);
            $log[] = ['id' => $id + 1, 'nr' => $detector['nr'], 't' => $timestamp, 'floor' => $detector['floor'], 'room' => $detector['room']] + $details;
            usort($log, fn ($a, $b) => [$b['t'], $b['id']] <=> [$a['t'], $a['id']]);
            return true;
        });
        $this->Update();
        return $stored;
    }

    private function ReadLog(): array
    {
        return json_decode($this->ReadAttributeString('Log'), true) ?: [];
    }

    /** Ändert das Protokoll unter einer Sperre, damit gleichzeitige Eingaben sich nicht überschreiben. */
    private function ChangeLog(callable $change): bool
    {
        $lock = 'RMP_Log_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new Exception('Das Protokoll ist gerade gesperrt, bitte noch einmal versuchen');
        }
        try {
            $log = $this->ReadLog();
            $changed = $change($log);
            if ($changed) {
                $this->WriteAttributeString('Log', json_encode($log, JSON_UNESCAPED_UNICODE));
            }
            return $changed;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    // ------------------------------------------------------------------
    // Melder und Fälligkeiten
    // ------------------------------------------------------------------

    /** Gültige Melder aus der Konfiguration. $errors erhält die Statuscodes gefundener Fehler. */
    private function GetDetectors(array &$errors): array
    {
        $out = [];
        $seen = [];
        foreach (json_decode($this->ReadPropertyString('Detectors'), true) ?: [] as $row) {
            $number = trim((string) ($row['Number'] ?? ''));
            if ($number === '' || in_array($number, $seen, true)) {
                $errors[] = 201;
                continue;
            }
            $seen[] = $number;

            $text = trim((string) ($row['ReplaceBy'] ?? ''));
            $replaceBy = 0;
            if ($text !== '') {
                $replaceBy = $this->ParseDate($text);
                if ($replaceBy === 0) {
                    $errors[] = 202;
                }
            }
            $out[] = [
                'nr'         => $number,
                'floor'      => (string) ($row['Floor'] ?? ''),
                'room'       => trim((string) ($row['Room'] ?? '')),
                'replaceBy'  => $replaceBy,
                'badReplace' => $text !== '' && $replaceBy === 0
            ];
        }
        return $out;
    }

    private function BuildData(): array
    {
        $now = $this->Now();
        $today = $this->Day($now);
        $soon = strtotime('+' . self::SOON_DAYS . ' days', $today);
        $interval = max(1, min(24, $this->ReadPropertyInteger('CheckMonths')));
        $checkLead = max(0, min(90, $this->ReadPropertyInteger('CheckLeadDays')));
        $lead = max(1, min(24, $this->ReadPropertyInteger('ReplaceLeadMonths')));
        $log = $this->ReadLog();

        $errors = [];
        $detectors = [];
        foreach ($this->GetDetectors($errors) as $d) {
            $last = 0;
            $defect = false;
            foreach ($log as $e) { // neueste zuerst
                if ($e['nr'] === $d['nr']) {
                    $last = $e['t'];
                    $defect = ($e['r'] ?? 'ok') === 'defect';
                    break;
                }
            }
            $due = $last === 0 ? 0 : $this->AddMonths($this->Day($last), $interval);
            $remind = $due === 0 || $today >= strtotime('-' . $checkLead . ' days', $due);
            $detectors[] = $d + [
                'last'       => $last,
                'due'        => $due,
                'defect'     => $defect,
                'level'      => $defect || $due <= $today ? 0 : ($remind || $due <= $soon ? 1 : 2), // 0 fällig oder Mangel, 1 bald, 2 in Ordnung
                'remind'     => $remind,
                'dueToday'   => $due === $today,
                'replaceDue' => $d['replaceBy'] > 0 && $today >= $this->AddMonths($d['replaceBy'], -$lead),
                'expired'    => $d['replaceBy'] > 0 && $d['replaceBy'] < $today
            ];
        }
        // Zeiten zusätzlich fertig formatiert, damit überall die Zeitzone des Servers gilt
        foreach ($log as &$e) {
            $e['text'] = date('d.m.Y, H:i', $e['t']) . ' Uhr';
        }
        unset($e);
        foreach ($detectors as &$d) {
            $d['lastText'] = $d['last'] ? date('d.m.Y, H:i', $d['last']) . ' Uhr' : '';
            $d['dueText'] = $d['due'] ? $this->FormatDate($d['due']) : '';
            $d['replaceText'] = $d['replaceBy'] ? $this->FormatDate($d['replaceBy']) : '';
        }
        unset($d);
        usort($detectors, [$this, 'CompareDetectors']);

        return [
            'detectors' => $detectors,
            'log'       => $log,
            'yearly'    => $interval === 12,
            'layout'    => $this->ReadPropertyString('ProtocolLayout'),
            'year'      => (int) date('Y', $now)
        ];
    }

    /** Reihenfolge der Melder: Geschoss, dann Raum, dann Nummer. Umlaute zählen wie ihre Grundbuchstaben, 2 kommt vor 10. */
    private function CompareDetectors(array $a, array $b): int
    {
        $plain = fn (string $s) => strtr($s, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ß' => 'ss']);
        foreach (['floor', 'room', 'nr'] as $field) {
            $order = strnatcasecmp($plain($a[$field]), $plain($b[$field]));
            if ($order !== 0) {
                return $order;
            }
        }
        return 0;
    }

    /** Aktuelle Zeit; eigene Methode, damit Tests ein Datum vorgeben können. */
    protected function Now(): int
    {
        return time();
    }

    private function Day(int $timestamp): int
    {
        return strtotime('today', $timestamp);
    }

    /** Monate addieren, ohne in den Folgemonat zu rutschen (31.05. minus 3 Monate = 28./29.02.). */
    private function AddMonths(int $day, int $months): int
    {
        $first = mktime(0, 0, 0, (int) date('n', $day) + $months, 1, (int) date('Y', $day));
        return mktime(0, 0, 0, (int) date('n', $first), min((int) date('j', $day), (int) date('t', $first)), (int) date('Y', $first));
    }

    private function ParseDate(string $text): int
    {
        if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $text, $m) || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return 0;
        }
        return max(0, (int) mktime(0, 0, 0, (int) $m[2], (int) $m[1], (int) $m[3]));
    }

    private function FormatDate(int $timestamp): string
    {
        return date('d.m.Y', $timestamp);
    }

    private function DisplayName(array $d): string
    {
        $place = implode(', ', array_filter([$d['room'], $d['floor']], fn ($s) => $s !== ''));
        return $d['nr'] . ($place !== '' ? ' (' . $place . ')' : '');
    }

    private function ScheduleDaily(): void
    {
        $now = $this->Now();
        $next = mktime(self::DAILY_HOUR, 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        if ($next <= $now) {
            $next = strtotime('+1 day', $next);
        }
        $this->SetTimerInterval('Daily', ($next - $now) * 1000);
    }

    // ------------------------------------------------------------------
    // Excel-Export
    // ------------------------------------------------------------------

    private function ExportName(): string
    {
        return 'Rauchmelder-Pruefprotokoll_' . date('Y-m-d_H-i', $this->Now()) . '.xlsx';
    }

    /** Zwei Blätter: Jahresübersicht (Prüfungen nebeneinander) und alle Prüfungen untereinander */
    private function BuildExcel(): string
    {
        $data = $this->BuildData();
        $title = [['Rauchmelder-Prüfprotokoll, Stand ' . date('d.m.Y, H:i', $this->Now()) . ' Uhr', RauchmelderXlsx::TITLE]];
        $head = fn (array $names) => array_map(fn ($n) => [$n, RauchmelderXlsx::HEAD], $names);
        $result = fn (array $e) => !isset($e['r']) ? '' : ($e['r'] === 'ok' ? 'OK' : 'Mangel');
        $style = fn (string $text) => $text === 'Mangel' ? RauchmelderXlsx::BAD : RauchmelderXlsx::GOOD;

        // entfernte Melder mit alten Prüfungen bleiben wie in der Kachel im Protokoll
        $detectors = array_column($data['detectors'], null, 'nr');
        foreach ($data['log'] as $e) {
            $detectors[$e['nr']] ??= ['nr' => $e['nr'], 'room' => $e['room'], 'floor' => $e['floor'], 'replaceBy' => 0];
        }
        uasort($detectors, [$this, 'CompareDetectors']);
        $replace = fn (string $nr) => [$detectors[$nr]['replaceBy'] ?: null, RauchmelderXlsx::DATE];

        $first = $data['year'];
        foreach ($data['log'] as $e) {
            $first = min($first, (int) date('Y', $e['t']));
        }
        $years = range($first, max($first + 9, $data['year']));
        $rows = [$title, [], $head(array_merge(['Nummer', 'Raum', 'Geschoss', 'Austauschbar bis'], array_map('strval', $years)))];
        foreach ($detectors as $d) {
            $row = [$d['nr'], $d['room'], $d['floor'], $replace($d['nr'])];
            foreach ($years as $year) {
                $texts = [];
                $bad = false;
                foreach ($data['log'] as $e) {
                    if ($e['nr'] === $d['nr'] && (int) date('Y', $e['t']) === $year) {
                        $texts[] = implode("\n", array_filter([date('d.m.Y H:i', $e['t']), $result($e), $e['by'] ?? '']));
                        $bad = $bad || $result($e) === 'Mangel';
                    }
                }
                $row[] = [implode("\n\n", $texts), $bad ? RauchmelderXlsx::BAD : RauchmelderXlsx::TEXT];
            }
            $rows[] = $row;
        }
        $xlsx = new RauchmelderXlsx();
        $xlsx->AddSheet('Jahresübersicht', $rows, array_merge([26, 20, 17, 18], array_fill(0, count($years), 17)), 1);

        $rows = [$title, [], $head(array_merge(['Datum', 'Nummer', 'Raum', 'Geschoss', 'Austauschbar bis'], self::POINTS, ['Ergebnis', 'Geprüft durch']))];
        foreach ($data['log'] as $e) {
            $row = [[$e['t'], RauchmelderXlsx::DATETIME], $e['nr'], $e['room'], $e['floor'], $replace($e['nr'])];
            foreach (array_keys(self::POINTS) as $i) {
                $row[] = isset($e['c']) ? ($e['c'][$i] ? 'ja' : 'nein') : '';
            }
            $rows[] = array_merge($row, [[$result($e), $style($result($e))], $e['by'] ?? '']);
        }
        $xlsx->AddSheet('Prüfungen', $rows, [18, 26, 20, 17, 18, 16, 18, 16, 12, 16], 0);
        return $xlsx->Build();
    }

    // ------------------------------------------------------------------
    // Meldezentrale
    // ------------------------------------------------------------------

    private function MessageKey(string $kind, string $number): string
    {
        return 'RAUCHMELDER:' . $this->InstanceID . ':' . $kind . ':' . $number;
    }

    private function MessageInstance(): int
    {
        if (!$this->ReadPropertyBoolean('SendMessages') || !function_exists('MZS_SetState')) {
            return 0;
        }
        $id = $this->ReadPropertyInteger('MessageInstanceID');
        if ($id === 0) {
            $id = IPS_GetInstanceListByModuleID(self::LOG_MODULE)[0] ?? 0;
        }
        return $id > 0 && IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === self::LOG_MODULE ? $id : 0;
    }

    /** Fällige Punkte als offene Meldung setzen, erledigte beenden. */
    private function SyncMessages(array $messages): void
    {
        // Gleichzeitige Aufrufe nacheinander, sonst ginge der Merkzettel „Sent“ durcheinander
        $lock = 'RMP_Sync_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            return;
        }
        try {
            $target = $this->MessageInstance();
            $sent = json_decode($this->ReadAttributeString('Sent'), true) ?: [];
            foreach ($sent as $key => $instance) {
                if ($instance === $target && isset($messages[$key])) {
                    continue;
                }
                if (function_exists('MZS_ClearState') && IPS_InstanceExists($instance)) {
                    $this->Try(fn () => @MZS_ClearState($instance, $key, isset($messages[$key]) ? '' : 'Rauchmelder-Erinnerung erledigt: ' . explode(':', $key, 4)[3]));
                }
                unset($sent[$key]);
            }
            if ($target > 0) {
                $severity = $this->ReadPropertyString('MessageSeverity');
                foreach ($messages as $key => $text) {
                    // SetState meldet nur beim ersten Mal, danach bleibt die Meldung offen
                    $this->Try(fn () => @MZS_SetState($target, $key, $severity, 'MAINTENANCE', 'Rauchmelder', $text));
                    $sent[$key] = $target;
                }
            }
            $this->WriteAttributeString('Sent', json_encode($sent, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Ein Fehler in der Meldezentrale darf das Eintragen einer Prüfung nicht stören. */
    private function Try(callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            $this->SendDebug('Meldezentrale', $e->getMessage(), 0);
        }
    }
}
