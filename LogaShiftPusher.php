<?php
/**
 * LOGA Portal - Shift Pusher
 * 
 * Pushes local DienstPlan shifts to LOGA.
 * Calculates expected shifts per user/date, diffs against current LOGA state,
 * and batches changes via the LOGA planshifts API.
 * 
 * Key logic:
 *   - O-suffix: workday→holiday permutation (1-4)
 *   - R-shift casing: r1/r2 lowercase, R3/R4 uppercase
 *   - Special users: hardcoded shifts (80/O/CA)
 *   - Base shift: from user_dienstart table (dienstart=2→O, else→A)
 *   - Only pusher-managed codes are deleted; foreign shifts (other
 *     departments) and protected shifts (AT) are preserved
 *   - Rufdienst (valid=2) is added on top of an existing base shift
 * 
 * @author  DienstPlan System
 * @date    2026-04-17
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/LogaLogger.php';
require_once __DIR__ . '/LogaClient.php';
require_once __DIR__ . '/LogaAuth.php';
require_once __DIR__ . '/LogaProcessor.php';
require_once __DIR__ . '/LogaSplitCreator.php';

class LogaShiftPusher {
    private mysqli $conn;
    private LogaLogger $logger;
    private LogaClient $client;
    private LogaAuth $auth;

    private string $dateFrom;
    private string $dateTo;
    private array $holidays = [];
    private array $shiftIdMap = [];
    /** @var array<string,?string> "uid|date" => base shift (cached per run) */
    private array $baseShiftCache = [];
    /** @var string[] PNRs allowed to have shifts from other departments */
    private array $multiDepartmentPnrs = [];
    /** @var array<int,string> local user id => LOGA PNR */
    private array $uidToPnr = [];
    /** Lazily created REST split creator (Dienstsplit). */
    private ?LogaSplitCreator $splitCreator = null;

    public function __construct(
        mysqli $conn,
        LogaClient $client,
        LogaAuth $auth,
        string $dateFrom,
        string $dateTo,
        ?LogaLogger $logger = null
    ) {
        $this->conn = $conn;
        $this->client = $client;
        $this->auth = $auth;
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->logger = $logger ?? LogaLogger::getInstance();
        $this->multiDepartmentPnrs = array_map('strval', LOGA_MULTI_DEPARTMENT_PNRS);

        $this->loadHolidays();
        $this->loadShiftIdMap();
        $this->loadUidToPnr();
    }

    private function loadUidToPnr(): void {
        $result = $this->conn->query("SELECT id, pnr FROM user WHERE pnr IS NOT NULL");
        while ($row = $result->fetch_assoc()) {
            $this->uidToPnr[(int)$row['id']] = (string)$row['pnr'];
        }
    }

    /**
     * Apply a per-user base-shift override (e.g. Gutu: AT instead of O within a
     * date range). Returns the shift unchanged when no rule matches.
     *
     * Protected target shifts (e.g. AT) are administered in LOGA and cannot be
     * written by the pusher, so the original shift is kept for those days.
     * calculateShiftChanges() then leaves days that already hold the protected
     * target untouched and fills the remaining days with the original shift
     * (O). Exception: on Rufdienst days (plan valid=2) the R shifts are added
     * on top of the existing protected/base shift without changing it.
     */
    private function applyBaseShiftOverride(string $pnr, string $date, string $shift): string {
        foreach (LOGA_BASE_SHIFT_OVERRIDES[$pnr] ?? [] as $rule) {
            $from  = $rule['from'] ?? '0000-00-00';
            $to    = $rule['to'] ?? '9999-12-31';
            $match = $rule['fromShift'] ?? '';
            if ($shift !== $match || $date < $from || $date > $to) {
                continue;
            }

            $toShift = (string)($rule['toShift'] ?? $shift);
            if (self::isProtectedShortcut($toShift)) {
                return $shift;
            }
            return $toShift;
        }
        return $shift;
    }

    /** Whether a shortcut is administered in LOGA and must not be pushed. */
    private static function isProtectedShortcut(string $shortcut): bool {
        $needle = strtoupper($shortcut);
        foreach (LOGA_PROTECTED_SHIFTS as $protected) {
            if (strtoupper((string)$protected) === $needle) {
                return true;
            }
        }
        return false;
    }

    /** Case-insensitive shortcut lookup for a list of shift structs. */
    private static function hasShortcutInsensitive(array $shifts, string $shortcut): bool {
        $needle = strtoupper($shortcut);
        foreach ($shifts as $shift) {
            if (strtoupper(self::shortcutOf($shift)) === $needle) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether LOGA already holds the protected target shift of an active
     * base-shift override for this user/date (e.g. Gutu's AT). Such days must
     * be left completely untouched: neither the protected shift nor an O may
     * be added or deleted there.
     */
    private function hasProtectedOverrideShift(string $pnr, string $date, array $shifts): bool {
        if (empty($shifts)) {
            return false;
        }
        foreach (LOGA_BASE_SHIFT_OVERRIDES[$pnr] ?? [] as $rule) {
            $from = $rule['from'] ?? '0000-00-00';
            $to   = $rule['to'] ?? '9999-12-31';
            if ($date < $from || $date > $to) {
                continue;
            }
            $target = (string)($rule['toShift'] ?? '');
            if ($target !== '' && self::isProtectedShortcut($target)
                && self::hasShortcutInsensitive($shifts, $target)) {
                return true;
            }
        }
        return false;
    }

    // ─── Public Interface ───────────────────────────────────────────────────

    /**
     * Preview mode: calculate all changes without sending to LOGA.
     * 
     * @param array $currentLogaData Current LOGA persons data (from fetcher)
     * @return array { changes: [...], summary: {...} }
     */
    public function preview(array $currentLogaData): array {
        $this->logger->info("Preview shift push for {$this->dateFrom} to {$this->dateTo}", 'ShiftPusher');

        $users = $this->getValidUsers();
        $currentShifts = $this->extractCurrentShifts($currentLogaData);

        $allChanges = [];
        $syncCount = 0;
        $skipCount = 0;

        foreach ($users as $user) {
            try {
                $changes = $this->calculateShiftChanges($user, $currentShifts[$user['pnr']] ?? []);
                if (empty($changes)) {
                    $skipCount++;
                    continue;
                }

                foreach ($changes as $change) {
                    $change['pnr'] = $user['pnr'];
                    $change['userName'] = $user['name'];
                    $allChanges[] = $change;
                }
                $syncCount++;
            } catch (\Exception $e) {
                $this->logger->error("Failed to calculate changes for user {$user['pnr']}: " . $e->getMessage(), 'ShiftPusher');
            }
        }

        $this->logger->info("Preview complete: {$syncCount} users with changes, {$skipCount} no changes", 'ShiftPusher');

        $splitIntents = LOGA_SPLIT_CREATE_ENABLED ? $this->collectMissingSplits($currentLogaData) : [];

        return [
            'changes' => $allChanges,
            'summary' => [
                'usersWithChanges' => $syncCount,
                'usersNoChanges'   => $skipCount,
                'totalChanges'     => count($allChanges),
                'totalAdds'        => array_sum(array_map(fn($c) => count($c['toAdd']), $allChanges)),
                'totalDeletes'     => array_sum(array_map(fn($c) => count($c['toDelete']), $allChanges)),
                'splitsToCreate'   => count($splitIntents),
            ],
            'splitsToCreate' => $splitIntents,
        ];
    }

    /**
     * Execute shift push to LOGA.
     * 
     * @param array $currentLogaData Current LOGA persons data (from fetcher)
     * @return array Result summary
     */
    public function push(array $currentLogaData): array {
        $this->logger->info("Starting shift push for {$this->dateFrom} to {$this->dateTo}", 'ShiftPusher');

        $users = $this->getValidUsers();
        $currentShifts = $this->extractCurrentShifts($currentLogaData);

        $this->logger->info("Found " . count($users) . " valid users to sync", 'ShiftPusher');

        $allChanges = [];
        $syncCount = 0;
        $skipCount = 0;

        foreach ($users as $user) {
            try {
                $changes = $this->calculateShiftChanges($user, $currentShifts[$user['pnr']] ?? []);
                if (empty($changes)) {
                    $skipCount++;
                    continue;
                }

                $this->logger->debug("User {$user['pnr']} has " . count($changes) . " changes", 'ShiftPusher');
                foreach ($changes as $change) {
                    $change['pnr'] = $user['pnr'];
                    $allChanges[] = $change;
                }
                $syncCount++;
            } catch (\Exception $e) {
                $this->logger->error("Failed to calculate changes for user {$user['pnr']}: " . $e->getMessage(), 'ShiftPusher');
            }
        }

        // Dienstsplit: LOGA ignores the split linkage in the REST planshifts
        // call, so a locally declared split that LOGA does not have yet is
        // created through the REST splitshift endpoint. Remove its parts from
        // the REST changes so the two do not fight.
        $splitResult = ['handled' => [], 'created' => 0, 'skipped' => 0];
        if (LOGA_SPLIT_CREATE_ENABLED && !empty($allChanges)) {
            $splitIntents = $this->collectMissingSplits($currentLogaData);

            // splitshift expects the source person's shift covering the whole
            // window. Send only the owner's base shift (full span, unlinked)
            // through planshifts first; never pre-create the partner.
            if (!empty($splitIntents)) {
                $this->sendSplitBaseShifts($splitIntents, $allChanges);
            }

            $splitResult = $this->createMissingSplits($currentLogaData);
            if (!empty($splitResult['handled'])) {
                $allChanges = $this->filterHandledSplitParts($allChanges, $splitResult['handled']);
            }
        }

        // Send all changes in batches
        $batchResult = ['success' => 0, 'failed' => 0];
        if (!empty($allChanges)) {
            $batchResult = $this->sendBatchedShiftChanges($allChanges);
        }

        $this->logger->info(
            "Shift push complete: {$syncCount} users with changes, {$skipCount} no changes, "
            . "{$batchResult['success']} batches OK, {$batchResult['failed']} batches failed, "
            . "{$splitResult['created']} splits created",
            'ShiftPusher'
        );

        return [
            'usersWithChanges' => $syncCount,
            'usersNoChanges'   => $skipCount,
            'totalChanges'     => count($allChanges),
            'batchesSuccess'   => $batchResult['success'],
            'batchesFailed'    => $batchResult['failed'],
            'splitsCreated'    => $splitResult['created'],
            'splitsSkipped'    => $splitResult['skipped'],
            'allSuccess'       => ($batchResult['failed'] === 0),
        ];
    }

    // ─── Holiday Management ─────────────────────────────────────────────────

    private function loadHolidays(): void {
        $startDate = new \DateTime($this->dateFrom);
        $endDate = new \DateTime($this->dateTo);
        $this->holidays = [];

        // Check if getFeastsMonth is available
        if (!function_exists('getFeastsMonth')) {
            // Include ft.php from the parent directory
            $ftPath = dirname(__DIR__) . '/ft.php';
            if (file_exists($ftPath)) {
                require_once $ftPath;
            } else {
                $this->logger->error("ft.php not found, holidays will not be loaded", 'ShiftPusher');
                return;
            }
        }

        while ($startDate <= $endDate) {
            $month = (int)$startDate->format('n');
            $year = (int)$startDate->format('Y');
            $monthTimestamp = mktime(0, 0, 0, $month, 1, $year);

            $monthHolidays = getFeastsMonth($monthTimestamp, "BW");
            foreach ($monthHolidays as $day) {
                $this->holidays[] = sprintf('%04d-%02d-%02d', $year, $month, $day);
            }

            $startDate->modify('first day of next month');
        }

        $this->logger->info("Loaded " . count($this->holidays) . " holidays", 'ShiftPusher');
    }

    private function loadShiftIdMap(): void {
        $result = $this->conn->query("SELECT shortcut, originalId FROM loga_shiftlist");
        while ($row = $result->fetch_assoc()) {
            $this->shiftIdMap[$row['shortcut']] = $row['originalId'];
        }
        $this->logger->info("Loaded " . count($this->shiftIdMap) . " shift mappings", 'ShiftPusher');
    }

    // ─── Workday / O-suffix Logic ───────────────────────────────────────────

    private function isWorkDay(string $date): bool {
        $dayOfWeek = (int)date('N', strtotime($date)); // 1=Monday, 7=Sunday
        return $dayOfWeek <= 5 && !in_array($date, $this->holidays);
    }

    /**
     * Get the O/R suffix based on current/next day workday status.
     *   Workday→Workday   = 1
     *   Workday→Holiday   = 2
     *   Holiday→Holiday   = 3
     *   Holiday→Workday   = 4
     */
    private function getOSuffix(string $date): string {
        $nextDate = date('Y-m-d', strtotime($date . ' +1 day'));
        $isCurrentWork = $this->isWorkDay($date);
        $isNextWork = $this->isWorkDay($nextDate);

        if ($isCurrentWork && $isNextWork) return '1';
        if ($isCurrentWork && !$isNextWork) return '2';
        if (!$isCurrentWork && !$isNextWork) return '3';
        if (!$isCurrentWork && $isNextWork) return '4';

        return '1'; // fallback
    }

    /**
     * Get R-shift shortcut with correct case.
     * r1/r2 = lowercase, R3/R4 = uppercase.
     */
    private function getRShiftWithSuffix(string $suffix): string {
        return match ($suffix) {
            '1' => 'r1',
            '2' => 'r2',
            '3' => 'R3',
            '4' => 'R4',
            default => 'R1',
        };
    }

    // ─── User Resolution ────────────────────────────────────────────────────

    /**
     * Get base shift type for a user on a given date.
     * dienstart=2 → 'O', else → 'A'
     */
    private function getBaseShift(int $uid, string $date): ?string {
        $cacheKey = $uid . '|' . $date;
        if (array_key_exists($cacheKey, $this->baseShiftCache)) {
            return $this->baseShiftCache[$cacheKey];
        }

        $stmt = $this->conn->prepare(
            "SELECT dienstart FROM user_dienstart WHERE uid = ? AND gueltigab <= ? AND gueltigbis >= ? ORDER BY gueltigab DESC LIMIT 1"
        );
        $stmt->bind_param("iss", $uid, $date, $date);
        $stmt->execute();
        $result = $stmt->get_result();

        $baseShift = null;
        if ($row = $result->fetch_assoc()) {
            $baseShift = ($row['dienstart'] == 2) ? 'O' : 'A';
        }
        $stmt->close();

        $this->baseShiftCache[$cacheKey] = $baseShift;
        return $baseShift;
    }

    /**
     * Get valid users for the sync period.
     * Includes regular DB users + special LOGA-only users.
     */
    private function getValidUsers(): array {
        $stmt = $this->conn->prepare(
            "SELECT DISTINCT u.id, u.pnr, u.name FROM user u WHERE u.pnr IS NOT NULL AND u.gueltigab <= ? AND u.gueltigbis >= ?"
        );
        $stmt->bind_param("ss", $this->dateTo, $this->dateFrom);
        $stmt->execute();
        $result = $stmt->get_result();

        $specialPnrs = array_keys(LOGA_SPECIAL_USERS);
        $users = [];
        $skipped = [];
        while ($row = $result->fetch_assoc()) {
            // Skip DB entries for special users — they are handled via LOGA_SPECIAL_USERS
            if (in_array($row['pnr'], $specialPnrs)) {
                $skipped[] = $row['pnr'];
                continue;
            }
            $users[] = $row;
        }
        $stmt->close();

        $this->logger->debug("DB users after filter: " . count($users) . ", skipped special PNRs: " . implode(',', $skipped), 'ShiftPusher');

        // Add special LOGA-only users
        foreach (LOGA_SPECIAL_USERS as $pnr => $info) {
            $users[] = [
                'id'   => null,
                'pnr'  => (string)$pnr,  // cast: PHP coerces numeric string keys to int
                'name' => $info['name'] . ' (Special - ' . $info['shift'] . ')',
            ];
        }

        $this->logger->info("Found " . count($users) . " valid users (incl. " . count(LOGA_SPECIAL_USERS) . " special)", 'ShiftPusher');
        return $users;
    }

    // ─── Shift Calculation ──────────────────────────────────────────────────

    /**
     * Extract current shift state from LOGA data.
     * Returns: [pnr => [date => [ shiftStruct, ... ]]]
     * where a shiftStruct is ['shortcut','splitId','order','timeFrom','timeTo','endsNextDay'].
     */
    private function extractCurrentShifts(array $logaData): array {
        $currentShifts = [];
        foreach ($logaData as $person) {
            $pnr = $person['manAkPnrVertnr']['pnr'] ?? null;
            if (!$pnr || !isset($person['shiftData'])) continue;

            $currentShifts[$pnr] = [];
            foreach ($person['shiftData'] as $date => $shiftDay) {
                if (!isset($shiftDay['shifts'])) continue;
                $shifts = [];
                foreach ($shiftDay['shifts'] as $shift) {
                    $sc = $shift['shortcut'] ?? null;
                    if (!$sc) continue;

                    $split    = is_array($shift['shiftSplitData'] ?? null) ? $shift['shiftSplitData'] : null;
                    $interval = is_array($shift['timeInterval'] ?? null) ? $shift['timeInterval'] : null;
                    $shifts[] = [
                        'shortcut'    => $sc,
                        'splitId'     => $split['splitShift_id'] ?? null,
                        'order'       => isset($split['order']) ? (int)$split['order'] : null,
                        'timeFrom'    => self::normalizeTime($interval['timeFrom'] ?? null),
                        'timeTo'      => self::normalizeTime($interval['timeTo'] ?? null),
                        'endsNextDay' => !empty($interval['endsNextDay']),
                        'objsId'      => $shift['objsId'] ?? null,
                        'objsMan'     => $shift['objsMan'] ?? null,
                    ];
                }
                if (!empty($shifts)) {
                    $currentShifts[$pnr][$date] = $shifts;
                }
            }
        }
        return $currentShifts;
    }

    /**
     * Calculate expected shifts for a single user and build diff against LOGA.
     */
    private function calculateShiftChanges(array $user, array $currentLogaShifts): array {
        $changes = [];
        $startDate = new \DateTime($this->dateFrom);
        $endDate = new \DateTime($this->dateTo);

        // Get local plan entries (only for DB users)
        $planEntries = [];
        if ($user['id'] !== null) {
            $planEntries = $this->getPlanEntries($user['id']);
        }

        $userIdentifier = $user['id'] ?? $user['pnr'];

        // DEBUG: log special user state
        if ($user['id'] === null) {
            $testDate = $this->dateFrom;
            $testExpected = $this->calculateExpectedShifts($userIdentifier, $testDate, []);
            $this->logger->debug("Special user {$user['pnr']}: id=null, identifier=" . var_export($userIdentifier, true) . ", inMap=" . var_export(isset(LOGA_SPECIAL_USERS[$userIdentifier]), true) . ", currentShiftDates=" . count($currentLogaShifts) . ", isWorkDay({$testDate})=" . var_export($this->isWorkDay($testDate), true) . ", expected(" . $testDate . ")=" . json_encode($testExpected) . ", holidays=" . json_encode($this->holidays), 'ShiftPusher');
        }

        // Reguli pentru utilizatorii din LOGA_MULTI_DEPARTMENT_PNRS (Gutu):
        //   - Ștergem doar codurile pe care le administrează pusher-ul (O/A,
        //     O1-O4, R/r1/r2/R3/R4, 80, CA și codurile din override).
        //     Shifturile altor abteilungen și cele protejate (ex. AT) rămân
        //     neatinse.
        //   - Zilele în care LOGA are deja ținta protejată a unui override
        //     (ex. AT la Gutu din 2026-10-01) rămân neatinse, cu excepția
        //     reconcilierii Rufdienst.
        //   - Oriunde nu există nimic se pune O. Dacă ziua conține deja un
        //     shift străin, acesta ține locul shiftului de bază.
        //   - Pe zilele de Rufdienst (plan valid=2) R-ul se adaugă peste
        //     shiftul de bază existent, fără a-l schimba.
        $pnr = isset($user['pnr']) ? (string)$user['pnr'] : null;
        // The merge/preserve behaviour only applies to users whose LOGA plan
        // may contain shifts from other departments (default: Gutu).
        $preserveForeign = $pnr !== null
            && in_array($pnr, $this->multiDepartmentPnrs, true);

        while ($startDate <= $endDate) {
            $dateStr = $startDate->format('Y-m-d');
            $currentLogaShiftsForDate = $currentLogaShifts[$dateStr] ?? [];
            $planEntry = $planEntries[$dateStr] ?? null;
            $planValue = is_array($planEntry) ? (int)$planEntry['valid'] : null;

            // ── Comportament vechi pentru ceilalți utilizatori ──────────────
            // Doar utilizatorii din LOGA_MULTI_DEPARTMENT_PNRS pot avea shifturi
            // de la alte abteilungen. Pentru restul păstrăm exact logica veche:
            // se șterge tot ce nu e protejat și se adaugă ce se așteaptă.
            if (!$preserveForeign) {
                // Never touch a day that contains a shift from another object
                // (e.g. Anästhesie's R2). Those shifts cannot be re-created
                // through this department's planshifts context.
                if (self::hasForeignShift($currentLogaShiftsForDate)) {
                    $startDate->modify('+1 day');
                    continue;
                }

                if ($pnr !== null && $this->hasProtectedOverrideShift($pnr, $dateStr, $currentLogaShiftsForDate)) {
                    $startDate->modify('+1 day');
                    continue;
                }

                $expectedShifts = $this->calculateExpectedShifts($userIdentifier, $dateStr, $planEntries);

                if (!$this->shiftsMatch($expectedShifts, $currentLogaShiftsForDate)) {
                    $toDelete = array_values(array_filter(
                        $currentLogaShiftsForDate,
                        static fn($s) => !self::isProtectedShortcut(self::shortcutOf($s))
                    ));
                    if (!empty($toDelete) || !empty($expectedShifts)) {
                        $changes[] = [
                            'date'           => $dateStr,
                            'currentShifts'  => $currentLogaShiftsForDate,
                            'expectedShifts' => $expectedShifts,
                            'toDelete'       => $toDelete,
                            'toAdd'          => $expectedShifts,
                        ];
                    }
                }

                $startDate->modify('+1 day');
                continue;
            }

            $baseShift = $this->resolveBaseShift($userIdentifier, $dateStr);

            // ── Rufdienst (plan valid=2) ────────────────────────────────────
            // Adăugăm R-ul peste shiftul de bază deja existent (ex. AT la
            // Gutu) și reconciliem doar turele de Rufdienst. Shiftul de bază
            // și shifturile străine nu sunt niciodată modificate aici.
            if ($planValue === 2) {
                $expectedShifts = $this->calculateExpectedShifts($userIdentifier, $dateStr, $planEntries);

                $dutyCurrent = array_values(array_filter(
                    $currentLogaShiftsForDate,
                    fn($s) => $this->isManagedShift($s)
                        && !self::isProtectedShortcut(self::shortcutOf($s))
                        && !$this->isBaseShiftCandidate($s, $baseShift)
                ));

                [$toDelete, $toAdd] = $this->diffShifts($expectedShifts, $dutyCurrent);

                if (!empty($toDelete) || !empty($toAdd)) {
                    // Keep base/foreign shifts visible in the log/expected set
                    // even though they are not part of the diff.
                    $preserved = array_values(array_filter(
                        $currentLogaShiftsForDate,
                        fn($s) => !$this->isManagedShift($s)
                            || self::isProtectedShortcut(self::shortcutOf($s))
                            || $this->isBaseShiftCandidate($s, $baseShift)
                    ));

                    $changes[] = [
                        'date'           => $dateStr,
                        'currentShifts'  => $currentLogaShiftsForDate,
                        'expectedShifts' => array_merge($expectedShifts, $preserved),
                        'toDelete'       => $toDelete,
                        'toAdd'          => $toAdd,
                    ];
                }

                $startDate->modify('+1 day');
                continue;
            }

            // Zile cu AT (sau altă țintă protejată) în LOGA: shiftul de bază
            // rămâne neatins. Reconciliem doar Rufdienst-ul rămas dintr-un plan
            // vechi (valid=2), ca să nu rămână R-uri orfane când planul se
            // schimbă înapoi la O / fără intrare.
            if ($pnr !== null && $this->hasProtectedOverrideShift($pnr, $dateStr, $currentLogaShiftsForDate)) {
                $staleRufdienst = array_values(array_filter(
                    $currentLogaShiftsForDate,
                    fn($s) => $this->isManagedShift($s)
                        && self::isRufdienstShortcut($s)
                        && !self::isProtectedShortcut(self::shortcutOf($s))
                ));

                if (!empty($staleRufdienst)) {
                    $changes[] = [
                        'date'           => $dateStr,
                        'currentShifts'  => $currentLogaShiftsForDate,
                        'expectedShifts' => [],
                        'toDelete'       => $staleRufdienst,
                        'toAdd'          => [],
                    ];
                }

                $startDate->modify('+1 day');
                continue;
            }

            $expectedShifts = $this->calculateExpectedShifts($userIdentifier, $dateStr, $planEntries);

            // Shifts we manage (known and not protected). Unknown/foreign and
            // protected shifts are opaque: they are kept and they already
            // occupy the day, so no home base shift is added on top.
            $managedCurrent = [];
            $hasOpaque = false;
            foreach ($currentLogaShiftsForDate as $shift) {
                if ($this->isManagedShift($shift) && !self::isProtectedShortcut(self::shortcutOf($shift))) {
                    $managedCurrent[] = $shift;
                } else {
                    $hasOpaque = true;
                }
            }

            if ($hasOpaque) {
                // A foreign/protected shift already fills the base slot: do
                // not add a base shift, and do not delete an existing one.
                $expectedShifts = array_values(array_filter(
                    $expectedShifts,
                    fn($s) => !$this->isBaseShiftCandidate($s, $baseShift)
                ));
                $managedCurrent = array_values(array_filter(
                    $managedCurrent,
                    fn($s) => !$this->isBaseShiftCandidate($s, $baseShift)
                ));
            }

            [$toDelete, $toAdd] = $this->diffShifts($expectedShifts, $managedCurrent);

            if (!empty($toDelete) || !empty($toAdd)) {
                $changes[] = [
                    'date'           => $dateStr,
                    'currentShifts'  => $currentLogaShiftsForDate,
                    'expectedShifts' => $expectedShifts,
                    'toDelete'       => $toDelete,
                    'toAdd'          => $toAdd,
                ];
            }

            $startDate->modify('+1 day');
        }

        return $changes;
    }

    /**
     * Whether a shift belongs to another LOGA object/department (e.g. the
     * Anästhesie R2 with objsId VSÄDAINS). Such shifts are visible in the
     * person's plan but are read-only for this department: the planshifts API
     * rejects re-adding them, so deleting them is irreversible. They must be
     * treated like unknown/foreign shifts.
     */
    private static function isForeignShift($shift): bool {
        if (!is_array($shift)) {
            return false;
        }
        $objsId = trim((string)($shift['objsId'] ?? ''));
        return $objsId !== '' && strcasecmp($objsId, LOGA_OBJS_ID) !== 0;
    }

    /** Whether any shift in the list belongs to another object/department. */
    private static function hasForeignShift(array $shifts): bool {
        foreach ($shifts as $shift) {
            if (self::isForeignShift($shift)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the pusher is allowed to delete this shift.
     *
     * Only shift codes the pusher itself can create are managed. Everything
     * else (e.g. shifts of other departments, AT, custom codes) is unknown and
     * therefore preserved, even if it happens to be mapped to a cellvalue.
     */
    private function isManagedShift($shift): bool {
        // Shifts from another object (e.g. Anästhesie) are never ours to edit,
        // even when their shortcut looks like one we normally manage (R2).
        if (self::isForeignShift($shift)) {
            return false;
        }
        $shortcut = strtoupper(self::shortcutOf($shift));
        if ($shortcut === '') {
            return false;
        }
        if (self::isPusherManagedShortcut($shortcut)) {
            return true;
        }
        // A base-shift override may introduce an additional code.
        foreach (LOGA_BASE_SHIFT_OVERRIDES as $rules) {
            foreach ($rules as $rule) {
                if (strtoupper((string)($rule['fromShift'] ?? '')) === $shortcut
                    || strtoupper((string)($rule['toShift'] ?? '')) === $shortcut) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Shift codes generated by the pusher, even if they lack a mapping. */
    private static function isPusherManagedShortcut(string $shortcut): bool {
        return (bool)preg_match('/^(O[1-4]?|A|R[1-4]?|80|CA)$/', strtoupper($shortcut));
    }

    /** Whether a shift belongs to the Rufdienst family (R, r1, r2, R3, R4). */
    private static function isRufdienstShortcut($shift): bool {
        return (bool)preg_match('/^R[1-4]?$/i', self::shortcutOf($shift));
    }

    /**
     * Whether a shift acts as the user's base shift on that day (e.g. Gutu's
     * O/AT). Base shifts are preserved on Rufdienst days.
     */
    private function isBaseShiftCandidate($shift, ?string $baseShift): bool {
        $shortcut = strtoupper(self::shortcutOf($shift));
        if ($baseShift !== null && $shortcut === strtoupper($baseShift)) {
            return true;
        }
        if (in_array($shortcut, ['O', 'A'], true)) {
            return true;
        }
        return self::isProtectedShortcut($shortcut);
    }

    /**
     * Base shift (after per-user overrides) for a user/date, or the hardcoded
     * shift for LOGA-only special users.
     */
    private function resolveBaseShift($userIdOrPnr, string $date): ?string {
        $pnrKey = (string)$userIdOrPnr;
        if (isset(LOGA_SPECIAL_USERS[$pnrKey])) {
            return (string)LOGA_SPECIAL_USERS[$pnrKey]['shift'];
        }

        $uid = (int)$userIdOrPnr;
        $baseShift = $this->getBaseShift($uid, $date);
        if ($baseShift === null) {
            return null;
        }

        $pnr = $this->uidToPnr[$uid] ?? null;
        if ($pnr !== null) {
            $baseShift = $this->applyBaseShiftOverride($pnr, $date, $baseShift);
        }
        return $baseShift;
    }

    /**
     * Multiset diff: returns [toDelete, toAdd] for the managed shifts.
     * Expected shifts carrying split metadata only match a current shift with
     * the same order (same rule as shiftsMatch()).
     */
    private function diffShifts(array $expected, array $current): array {
        $remaining = $current;
        $toAdd = [];

        foreach ($expected as $expectedShift) {
            $matchIndex = null;
            foreach ($remaining as $index => $currentShift) {
                if (self::shortcutOf($expectedShift) === self::shortcutOf($currentShift)
                    && $this->splitSatisfied($expectedShift, $currentShift)) {
                    $matchIndex = $index;
                    break;
                }
            }
            if ($matchIndex === null) {
                $toAdd[] = $expectedShift;
            } else {
                unset($remaining[$matchIndex]);
            }
        }

        return [array_values($remaining), $toAdd];
    }

    /**
     * Get plan entries for a user in the sync range.
     * Returns [ date => ['valid','splitId','splitOrder','timeFrom','timeTo','endsNextDay'] ].
     */
    private function getPlanEntries(int $uid): array {
        $stmt = $this->conn->prepare(
            "SELECT datum, valid, split_id, split_order, time_from, time_to, ends_next_day "
            . "FROM plan WHERE uid = ? AND datum BETWEEN ? AND ? AND valid IN (1, 2)"
        );
        $stmt->bind_param("iss", $uid, $this->dateFrom, $this->dateTo);
        $stmt->execute();
        $result = $stmt->get_result();

        $entries = [];
        while ($row = $result->fetch_assoc()) {
            $entries[$row['datum']] = [
                'valid'       => (int)$row['valid'],
                'splitId'     => $row['split_id'] ?? null,
                'splitOrder'  => $row['split_order'] !== null ? (int)$row['split_order'] : null,
                'timeFrom'    => self::normalizeTime($row['time_from'] ?? null),
                'timeTo'      => self::normalizeTime($row['time_to'] ?? null),
                'endsNextDay' => !empty($row['ends_next_day']),
            ];
        }
        $stmt->close();
        return $entries;
    }

    /**
     * Calculate expected shifts for a user/date.
     * Handles special users and regular users differently.
     * Returns an array of shift structs: ['shortcut','splitId','order','timeFrom','timeTo','endsNextDay'].
     */
    private function calculateExpectedShifts($userIdOrPnr, string $date, array $planEntries): array {
        // Special users (identified by PNR string; cast because PHP coerces numeric string keys to int)
        $pnrKey = (string)$userIdOrPnr;
        if (isset(LOGA_SPECIAL_USERS[$pnrKey])) {
            $shift = LOGA_SPECIAL_USERS[$pnrKey]['shift'];
            $workdaysOnly = LOGA_SPECIAL_USERS[$pnrKey]['workdaysOnly'] ?? true;

            return ($workdaysOnly && !$this->isWorkDay($date)) ? [] : [self::makeShift($shift)];
        }

        // Regular user (integer UID)
        $uid = (int)$userIdOrPnr;
        $baseShift = $this->getBaseShift($uid, $date);
        if (!$baseShift) return [];

        // Per-user base-shift override (e.g. Gutu: AT instead of O).
        $pnr = $this->uidToPnr[$uid] ?? null;
        if ($pnr !== null) {
            $baseShift = $this->applyBaseShiftOverride($pnr, $date, $baseShift);
        }
        // The 'O' base day shift used by plan value 1 (duty days) can be
        // overridden independently of the no-plan base shift.
        $baseDayShift = 'O';
        if ($pnr !== null) {
            $baseDayShift = $this->applyBaseShiftOverride($pnr, $date, 'O');
        }

        $isWorkDay = $this->isWorkDay($date);
        $planEntry = $planEntries[$date] ?? null;

        // Split metadata applies to the suffixed ("real") shift of the plan entry.
        $split = null;
        if (is_array($planEntry) && !empty($planEntry['splitId'])) {
            $split = [
                'splitId'     => $planEntry['splitId'],
                'order'       => $planEntry['splitOrder'] ?? null,
                'timeFrom'    => $planEntry['timeFrom'] ?? null,
                'timeTo'      => $planEntry['timeTo'] ?? null,
                'endsNextDay' => !empty($planEntry['endsNextDay']),
            ];
        }

        // Plan value 1 = O shifts
        if ($planEntry && (int)$planEntry['valid'] === 1) {
            $suffix = $this->getOSuffix($date);
            return $isWorkDay
                ? [self::makeShift($baseDayShift), self::makeShift("O{$suffix}", $split)]
                : [self::makeShift("O{$suffix}", $split)];
        }

        // Plan value 2 = R shifts
        if ($planEntry && (int)$planEntry['valid'] === 2) {
            $suffix = $this->getOSuffix($date);
            $rShift = $this->getRShiftWithSuffix($suffix);
            return $isWorkDay
                ? [self::makeShift('R'), self::makeShift($rShift, $split)]
                : [self::makeShift($rShift, $split)];
        }

        // No plan entry: base shift on workdays, nothing on weekends
        return $isWorkDay ? [self::makeShift($baseShift)] : [];
    }

    /**
     * Build a normalized shift struct.
     */
    private static function makeShift(string $shortcut, ?array $split = null): array {
        return [
            'shortcut'    => $shortcut,
            'splitId'     => $split['splitId'] ?? null,
            'order'       => $split['order'] ?? null,
            'timeFrom'    => $split['timeFrom'] ?? null,
            'timeTo'      => $split['timeTo'] ?? null,
            'endsNextDay' => !empty($split['endsNextDay']),
        ];
    }

    /**
     * Normalize a LOGA/DB time value ("08:30:00.000") into "HH:MM:SS".
     */
    private static function normalizeTime(?string $value): ?string {
        if ($value === null || $value === '') return null;
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $value, $m)) {
            return sprintf('%02d:%02d:%02d', (int)$m[1], (int)$m[2], (int)($m[3] ?? 0));
        }
        return null;
    }

    /**
     * Return the shortcut of a shift struct or plain string.
     */
    private static function shortcutOf($shift): string {
        return is_array($shift) ? (string)($shift['shortcut'] ?? '') : (string)$shift;
    }

    /**
     * Compare two shift arrays (order-insensitive), taking split metadata into
     * account only when the expected (local) side declares a split. This keeps
     * the push from stripping a split that exists in LOGA but is not yet known
     * locally, while still pushing splits configured locally.
     */
    private function shiftsMatch(array $expected, array $current): bool {
        if (count($expected) !== count($current)) {
            return false;
        }

        $currentByShortcut = [];
        foreach ($current as $shift) {
            $currentByShortcut[self::shortcutOf($shift)][] = $shift;
        }

        foreach ($expected as $exp) {
            $shortcut = self::shortcutOf($exp);
            if (empty($currentByShortcut[$shortcut])) {
                return false;
            }

            $matched = false;
            foreach ($currentByShortcut[$shortcut] as $index => $cur) {
                if ($this->splitSatisfied($exp, $cur)) {
                    unset($currentByShortcut[$shortcut][$index]);
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the current LOGA shift satisfies the split requirement of the
     * expected local shift. No declared split → always satisfied.
     */
    private function splitSatisfied($expected, $current): bool {
        $expectedSplit = is_array($expected) ? ($expected['splitId'] ?? null) : null;
        if ($expectedSplit === null || $expectedSplit === '') {
            return true;
        }
        if (!is_array($current)) {
            return false;
        }

        $currentSplit = $current['splitId'] ?? null;
        if ($currentSplit === null || $currentSplit === '') {
            // LOGA has no split here yet → it has to be created.
            return false;
        }

        // Both sides are split parts. LOGA assigns its own splitShift_id, so a
        // locally created split legitimately carries a different id; treat the
        // parts as equal when their order matches instead of rewriting LOGA's
        // split. The authoritative id is adopted by the next pull.
        return (int)($current['order'] ?? -1) === (int)($expected['order'] ?? -1);
    }

    // ─── Dienstsplit creation (REST splitshift) ──────────────────────────────

    /** Whether any shift in the list uses the given shortcut. */
    private static function hasShortcut(array $shifts, string $shortcut): bool {
        foreach ($shifts as $shift) {
            if (self::shortcutOf($shift) === $shortcut) {
                return true;
            }
        }
        return false;
    }

    /** The split shift shortcut for a plan value (1→O{suffix}, 2→r/R{suffix}). */
    private function splitShiftShortcut(int $valid, string $date): ?string {
        $suffix = $this->getOSuffix($date);
        return match ($valid) {
            1 => 'O' . $suffix,
            2 => $this->getRShiftWithSuffix($suffix),
            default => null,
        };
    }

    /**
     * Local split groups (order 0 = owner, order 1 = partner) in the sync range.
     *
     * @return array<string,array{date:string,parts:array<int,array{uid:int,valid:int}>}>
     */
    private function getLocalSplitGroups(): array {
        $stmt = $this->conn->prepare(
            "SELECT split_id, datum, uid, split_order, valid, "
            . "time_from, time_to, ends_next_day FROM plan "
            . "WHERE split_id IS NOT NULL AND datum BETWEEN ? AND ? AND valid IN (1, 2) "
            . "ORDER BY split_id, split_order"
        );
        $stmt->bind_param("ss", $this->dateFrom, $this->dateTo);
        $stmt->execute();
        $result = $stmt->get_result();

        $groups = [];
        while ($row = $result->fetch_assoc()) {
            $sid = (string)$row['split_id'];
            if (!isset($groups[$sid])) {
                $groups[$sid] = ['date' => $row['datum'], 'parts' => []];
            }
            $groups[$sid]['parts'][(int)$row['split_order']] = [
                'uid'         => (int)$row['uid'],
                'valid'       => (int)$row['valid'],
                'timeFrom'    => self::normalizeTime($row['time_from'] ?? null),
                'timeTo'      => self::normalizeTime($row['time_to'] ?? null),
                'endsNextDay' => !empty($row['ends_next_day']),
            ];
        }
        $stmt->close();
        return $groups;
    }

    /**
     * Local splits that LOGA does not have yet and that can be created.
     *
     * Only brand-new splits are returned: if either side already carries the
     * split shortcut as a plain (unlinked) shift, the group is left to the
     * normal REST path. A split that already exists in LOGA is skipped.
     *
     * @return array<int,array{splitId:string,date:string,ownerPnr:string,partnerPnr:string,shortcut:string,shiftOriginalId:string,ownerTimeFrom:string,ownerTimeTo:string,partnerTimeFrom:string,partnerTimeTo:string}>
     */
    private function collectMissingSplits(array $currentLogaData): array {
        $currentShifts = $this->extractCurrentShifts($currentLogaData);
        $groups = $this->getLocalSplitGroups();
        $intents = [];

        foreach ($groups as $splitId => $group) {
            $owner   = $group['parts'][0] ?? null;
            $partner = $group['parts'][1] ?? null;
            if (!$owner || !$partner) {
                $this->logger->debug("Split {$splitId}: needs both order 0 and 1, skipped", 'ShiftPusher');
                continue;
            }

            $date       = $group['date'];
            $ownerPnr   = $this->uidToPnr[$owner['uid']] ?? null;
            $partnerPnr = $this->uidToPnr[$partner['uid']] ?? null;
            if (!$ownerPnr || !$partnerPnr) {
                $this->logger->debug("Split {$splitId}: missing PNR, skipped", 'ShiftPusher');
                continue;
            }

            $times = [
                $owner['timeFrom']   ?? null,
                $owner['timeTo']     ?? null,
                $partner['timeFrom'] ?? null,
                $partner['timeTo']   ?? null,
            ];
            if (in_array(null, $times, true) || in_array('', $times, true)) {
                $this->logger->error(
                    "Split {$splitId} ({$date}): missing split times (owner "
                    . ($owner['timeFrom'] ?? '?') . '-' . ($owner['timeTo'] ?? '?')
                    . ', partner ' . ($partner['timeFrom'] ?? '?') . '-' . ($partner['timeTo'] ?? '?') . ')',
                    'ShiftPusher'
                );
                continue;
            }

            $shortcut = $this->splitShiftShortcut((int)$owner['valid'], $date);
            if ($shortcut === null || !isset($this->shiftIdMap[$shortcut])) {
                $this->logger->error("Split {$splitId}: no LOGA shift mapping for '{$shortcut}' on {$date}", 'ShiftPusher');
                continue;
            }

            $ownerShifts   = $currentShifts[$ownerPnr][$date] ?? [];
            $partnerShifts = $currentShifts[$partnerPnr][$date] ?? [];

            // Already a split in LOGA → nothing to create.
            $splitExists = false;
            foreach ($ownerShifts as $s) {
                if (!empty($s['splitId'])) { $splitExists = true; break; }
            }
            if ($splitExists) {
                continue;
            }

            // Brand-new only: do not fight an existing unlinked shift.
            if (self::hasShortcut($ownerShifts, $shortcut) || self::hasShortcut($partnerShifts, $shortcut)) {
                $this->logger->info("Split {$splitId}: LOGA already has a '{$shortcut}' shift on {$date}; not auto-creating", 'ShiftPusher');
                continue;
            }

            $intents[] = [
                'splitId'          => (string)$splitId,
                'date'             => $date,
                'ownerPnr'         => (string)$ownerPnr,
                'partnerPnr'       => (string)$partnerPnr,
                'shortcut'         => $shortcut,
                'shiftOriginalId'  => $this->shiftIdMap[$shortcut],
                'ownerTimeFrom'    => (string)$owner['timeFrom'],
                'ownerTimeTo'      => (string)$owner['timeTo'],
                'partnerTimeFrom'  => (string)$partner['timeFrom'],
                'partnerTimeTo'    => (string)$partner['timeTo'],
            ];
        }

        return $intents;
    }

    /**
     * Send the owner's base shift (no split metadata) before the REST split.
     *
     * The browser sequence requires the source person's shift to cover the
     * complete window before splitshift divides it into the two parts:
     *   - owner: base O4/R4 spanning owner start → partner end,
     *   - partner: no shift at all on that day.
     */
    private function sendSplitBaseShifts(array $intents, array $changes): void {
        $prepared = [];

        foreach ($intents as $intent) {
            foreach ($changes as $change) {
                if ((string)$change['pnr'] !== (string)$intent['ownerPnr']
                    || $change['date'] !== $intent['date']) {
                    continue;
                }

                $toAdd = [];
                foreach ($change['toAdd'] as $shift) {
                    if (!is_array($shift)) {
                        $toAdd[] = $shift;
                        continue;
                    }
                    // Strip split linkage: this is the unlinked base shift.
                    $shift['splitId'] = null;
                    $shift['order']   = null;
                    // The source shift must span both parts; the REST split
                    // endpoint then assigns the individual part windows.
                    if (strcasecmp(self::shortcutOf($shift), (string)$intent['shortcut']) === 0) {
                        $shift['timeFrom'] = $intent['ownerTimeFrom'];
                        $shift['timeTo']   = $intent['partnerTimeTo'];
                    }
                    $toAdd[] = $shift;
                }

                $prepared[] = [
                    'pnr'            => $change['pnr'],
                    'date'           => $change['date'],
                    'currentShifts'  => $change['currentShifts'],
                    'expectedShifts' => $change['expectedShifts'],
                    'toAdd'          => $toAdd,
                    'toDelete'       => $change['toDelete'],
                ];
                break;
            }
        }

        if (!empty($prepared)) {
            $this->logger->info(
                'Sending ' . count($prepared) . ' split base shift(s) for owner(s)',
                'ShiftPusher'
            );
            $this->sendBatchedShiftChanges($prepared);
        }
    }

    /**
     * Create the missing splits in LOGA through the REST splitshift endpoint.
     *
     * @return array{handled:array<string,array<string,bool>>,created:int,skipped:int}
     */
    private function createMissingSplits(array $currentLogaData): array {
        $intents = $this->collectMissingSplits($currentLogaData);
        $handled = [];
        $created = 0;
        $failed  = 0;

        foreach ($intents as $intent) {
            try {
                $this->getSplitCreator()->create(
                    $intent['ownerPnr'],
                    $intent['partnerPnr'],
                    $intent['date'],
                    $intent['shiftOriginalId'],
                    $intent['ownerTimeFrom'],
                    $intent['ownerTimeTo'],
                    $intent['partnerTimeFrom'],
                    $intent['partnerTimeTo']
                );
                $handled[$intent['ownerPnr']][$intent['date']] = true;
                $handled[$intent['partnerPnr']][$intent['date']] = true;
                $created++;
                $this->logger->info(
                    "Split created in LOGA: {$intent['date']} owner={$intent['ownerPnr']} "
                    . "partner={$intent['partnerPnr']} shift={$intent['shiftOriginalId']}",
                    'ShiftPusher'
                );
            } catch (\Throwable $e) {
                $failed++;
                $this->logger->error(
                    "Split creation failed for {$intent['date']} "
                    . "({$intent['ownerPnr']}/{$intent['partnerPnr']}): " . $e->getMessage(),
                    'ShiftPusher'
                );
            }
        }

        return ['handled' => $handled, 'created' => $created, 'skipped' => $failed];
    }

    /**
     * Remove the split parts (those carrying a splitId) for the (pnr,date)
     * pairs whose split was just created via REST splitshift, so the planshifts
     * push does not add them again as unlinked shifts.
     */
    private function filterHandledSplitParts(array $changes, array $handled): array {
        $out = [];
        foreach ($changes as $change) {
            $pnr  = (string)$change['pnr'];
            $date = $change['date'];

            if (isset($handled[$pnr][$date])) {
                $isSplitPart = fn($s) => is_array($s) && !empty($s['splitId']);
                $change['toAdd']    = array_values(array_filter($change['toAdd'], fn($s) => !$isSplitPart($s)));
                $change['toDelete'] = array_values(array_filter($change['toDelete'], fn($s) => !$isSplitPart($s)));
            }

            if (!empty($change['toAdd']) || !empty($change['toDelete'])) {
                $out[] = $change;
            }
        }
        return $out;
    }

    /** Lazily create the REST split creator. */
    private function getSplitCreator(): LogaSplitCreator {
        if ($this->splitCreator === null) {
            $this->splitCreator = new LogaSplitCreator(
                $this->client,
                $this->auth->getRuntimeConfig(),
                $this->logger
            );
        }
        return $this->splitCreator;
    }

    // ─── LOGA API Communication ─────────────────────────────────────────────

    /**
     * Send shift changes in batches to LOGA.
     */
    private function sendBatchedShiftChanges(array $allChanges): array {
        $batchSize = LOGA_DEFAULT_BATCH_SIZE;
        $batches = array_chunk($allChanges, $batchSize);
        $result = ['success' => 0, 'failed' => 0];

        $this->logger->info("Sending " . count($allChanges) . " changes in " . count($batches) . " batches", 'ShiftPusher');

        foreach ($batches as $batchIndex => $batch) {
            $batchNum = $batchIndex + 1;
            $maxRetries = 3;
            $batchSuccess = false;

            for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
                try {
                    $this->logger->info("Sending batch {$batchNum}/" . count($batches) . " (attempt {$attempt})", 'ShiftPusher');
                    $this->sendSingleBatch($batch, $batchNum, count($batches));
                    $batchSuccess = true;
                    break;
                } catch (\Exception $e) {
                    $this->logger->error("Batch {$batchNum} attempt {$attempt} failed: " . $e->getMessage(), 'ShiftPusher');
                    if ($attempt < $maxRetries) {
                        sleep(5);
                    }
                }
            }

            if ($batchSuccess) {
                $result['success']++;
            } else {
                $result['failed']++;
                $this->logger->error("Batch {$batchNum} failed permanently after {$maxRetries} attempts", 'ShiftPusher');
            }

            // Rate limiting between batches
            $this->client->batchDelay();
        }

        return $result;
    }

    /**
     * Send a single batch of shift changes to LOGA.
     */
    private function sendSingleBatch(array $changes, int $batchNum, int $totalBatches): void {
        $shiftToPlanParams = [];

        foreach ($changes as $change) {
            $currentLabels  = implode(',', array_map([__CLASS__, 'shortcutOf'], $change['currentShifts']));
            $expectedLabels = implode(',', array_map([__CLASS__, 'shortcutOf'], $change['expectedShifts']));
            $this->logger->info(
                "Batch {$batchNum}/{$totalBatches}: {$change['pnr']} on {$change['date']}: "
                . $currentLabels . " → " . $expectedLabels,
                'ShiftPusher'
            );

            // Prepare shifts for deletion
            $shiftsForDelete = [];
            foreach ($change['toDelete'] as $shift) {
                $shortcut = self::shortcutOf($shift);
                if (isset($this->shiftIdMap[$shortcut])) {
                    $shiftsForDelete[] = $this->buildShiftParam($this->shiftIdMap[$shortcut], is_array($shift) ? $shift : null);
                } else {
                    $this->logger->error("Shift mapping not found for deletion: {$shortcut}", 'ShiftPusher');
                }
            }

            // Prepare shifts for addition
            $shiftsForAdd = [];
            foreach ($change['toAdd'] as $shift) {
                $shortcut = self::shortcutOf($shift);
                if (isset($this->shiftIdMap[$shortcut])) {
                    $shiftsForAdd[] = $this->buildShiftParam($this->shiftIdMap[$shortcut], is_array($shift) ? $shift : null);
                } else {
                    $this->logger->error("Shift mapping not found for addition: {$shortcut}", 'ShiftPusher');
                }
            }

            $shiftToPlanParams[] = [
                'objektId'         => LOGA_OBJEKT_ID,
                'objektPath'       => LOGA_OBJEKT_PATH,
                'manAkPnrVertnr'   => [
                    'man'    => LOGA_MANDANT,
                    'ak'     => LOGA_MANDANT,
                    'pnr'    => $change['pnr'],
                    'vertnr' => 1,
                ],
                'date'             => $change['date'],
                'shiftsForAdd'     => $shiftsForAdd,
                'shiftsForUpdate'  => [],
                'shiftsForDelete'  => $shiftsForDelete,
            ];
        }

        if (empty($shiftToPlanParams)) return;

        $payload = [
            'clientContext'   => $this->buildClientContext(),
            'shiftToPlanParam' => $shiftToPlanParams,
        ];

        $this->sendPlanShiftsRequest($payload);
        $this->logger->info("Batch {$batchNum}/{$totalBatches} sent: " . count($shiftToPlanParams) . " operations", 'ShiftPusher');
    }

    /**
     * Build a shift parameter object for the planshifts API.
     * When $shift carries split metadata (Dienstsplit) the split linkage and
     * order are forwarded so LOGA keeps the duty split between the persons.
     */
    private function buildShiftParam(string $originalId, ?array $shift = null): array {
        return [
            'id'               => $originalId,
            'timeFrom'         => $shift['timeFrom'] ?? null,
            'timeTo'           => $shift['timeTo'] ?? null,
            'splitShift_id'    => $shift['splitId'] ?? null,
            'order'            => $shift['order'] ?? null,
            'dienstgruppeId'   => null,
        ];
    }

    /**
     * Build the client context for the LOGA API.
     */
    private function buildClientContext(): array {
        return [
            'interval'      => ['dateFrom' => $this->dateFrom, 'dateTo' => $this->dateTo],
            'countryNls'    => '000',
            'man'           => LOGA_MANDANT,
            'contextRoleId' => LOGA_CONTEXT_ROLE_ID,
        ];
    }

    /**
     * Send planshifts request to LOGA.
     */
    private function sendPlanShiftsRequest(array $payload): void {
        $decoded = $this->client->apiRequest('private/api/spepdatachangeservice/planshifts', $payload);

        // Check for API-level error
        if (isset($decoded['error']) && $decoded['error'] === true) {
            $errorMsg = "LOGA planshifts error";
            if (!empty($decoded['errorMessages'])) {
                $errorMsg .= ": " . implode(', ', $decoded['errorMessages']);
            }
            throw new \RuntimeException($errorMsg);
        }

        // Log messages
        if (!empty($decoded['saveMessages'])) {
            $this->logger->info("LOGA: " . implode(', ', $decoded['saveMessages']), 'ShiftPusher');
        }
        if (!empty($decoded['warningMessages'])) {
            $this->logger->info("LOGA warnings: " . implode(', ', $decoded['warningMessages']), 'ShiftPusher');
        }
    }
}
