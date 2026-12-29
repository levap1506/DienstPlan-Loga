<?php
/**
 * LOGA Portal - Split Shift Creator
 *
 * Creates a linked Dienstsplit in LOGA through the REST endpoint
 * `private/api/spepdatachangeservice/splitshift` (captured from the browser on
 * 2027-02-21 / 2027-01). One request carries the owner as source person and
 * both split parts (person + time window) in `splitData`; LOGA assigns the
 * authoritative splitShift_id and confirms with {"ok":true}.
 *
 * Replaces the legacy encrypted Mask/privateRPC sequence (open mask, month,
 * checkapprovals, owner/partner templates), which was brittle and ignored the
 * requested shift times.
 *
 * @author  DienstPlan System
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/LogaLogger.php';
require_once __DIR__ . '/LogaClient.php';

class LogaSplitCreator {
    private LogaClient $client;
    private LogaLogger $logger;

    /**
     * @param array $runtimeConfig Kept for backwards compatibility; the REST
     *                             splitshift endpoint does not need GWT config.
     */
    public function __construct(LogaClient $client, array $runtimeConfig = [], ?LogaLogger $logger = null) {
        $this->client = $client;
        $this->logger = $logger ?? LogaLogger::getInstance();
    }

    /**
     * Create a linked split duty in LOGA.
     *
     * @param string $ownerPnr        PNR of the primary (order 0) person
     * @param string $partnerPnr      PNR of the second (order 1) person
     * @param string $date            Split date (YYYY-MM-DD)
     * @param string $shiftOriginalId LOGA shift id, e.g. '*|ÄDNCHR06|O4'
     * @param string $ownerTimeFrom   Owner part start time (HH:MM or HH:MM:SS)
     * @param string $ownerTimeTo     Owner part end time
     * @param string $partnerTimeFrom Partner part start time
     * @param string $partnerTimeTo   Partner part end time
     * @param string $contextRoleId   LOGA context role id
     * @return array
     */
    public function create(
        string $ownerPnr,
        string $partnerPnr,
        string $date,
        string $shiftOriginalId,
        ?string $ownerTimeFrom = null,
        ?string $ownerTimeTo = null,
        ?string $partnerTimeFrom = null,
        ?string $partnerTimeTo = null,
        string $contextRoleId = LOGA_CONTEXT_ROLE_ID
    ): array {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \InvalidArgumentException("Invalid split date: {$date}");
        }
        if ($ownerPnr === '' || $partnerPnr === '') {
            throw new \InvalidArgumentException('Split requires both owner and partner PNR');
        }
        if ($shiftOriginalId === '') {
            throw new \InvalidArgumentException('Split requires a LOGA shift id');
        }

        $yearMonth = substr($date, 0, 7);
        $monthTs   = strtotime($yearMonth . '-01');
        if ($monthTs === false) {
            throw new \InvalidArgumentException("Invalid split month: {$yearMonth}");
        }
        $from = $yearMonth . '-01';
        $to   = date('Y-m-t', $monthTs);

        $ownerFrom   = self::clockTime($ownerTimeFrom, 'owner start');
        $ownerTo     = self::clockTime($ownerTimeTo, 'owner end');
        $partnerFrom = self::clockTime($partnerTimeFrom, 'partner start');
        $partnerTo   = self::clockTime($partnerTimeTo, 'partner end');

        // The browser sends checkapprovals with the concrete owner/date right
        // before the split request. Keep it for parity and validation.
        $this->checkApprovals($ownerPnr, $date, $contextRoleId);

        $this->logger->info(
            "Creating LOGA split via REST: owner={$ownerPnr} partner={$partnerPnr} "
            . "date={$date} shift={$shiftOriginalId} "
            . "owner={$ownerFrom}-{$ownerTo} partner={$partnerFrom}-{$partnerTo}",
            'SplitCreator'
        );

        $payload = [
            'clientContext' => [
                'interval'      => ['dateFrom' => $from, 'dateTo' => $to],
                'countryNls'    => LOGA_COUNTRY_NLS,
                'man'           => LOGA_MANDANT,
                'contextRoleId' => $contextRoleId,
            ],
            'objektId'     => LOGA_OBJEKT_ID,
            'shiftId'      => $shiftOriginalId,
            'shiftDate'    => $date,
            'sourcePerson' => self::person($ownerPnr),
            'splitId'      => null,
            'splitData'    => [
                [
                    'person'   => self::person($ownerPnr),
                    'timeFrom' => $ownerFrom,
                    'timeTo'   => $ownerTo,
                ],
                [
                    'person'   => self::person($partnerPnr),
                    'timeFrom' => $partnerFrom,
                    'timeTo'   => $partnerTo,
                ],
            ],
        ];

        $decoded = $this->client->apiRequest(
            'private/api/spepdatachangeservice/splitshift',
            $payload
        );

        $hasError = !empty($decoded['error'])
            || (array_key_exists('ok', $decoded) && $decoded['ok'] === false);
        if ($hasError) {
            $messages = [];
            foreach (['errorMessages', 'warningMessages'] as $key) {
                if (!empty($decoded[$key]) && is_array($decoded[$key])) {
                    $messages = array_merge($messages, $decoded[$key]);
                }
            }
            $suffix = $messages ? ': ' . implode(', ', $messages) : '';
            throw new \RuntimeException('LOGA splitshift error' . $suffix);
        }

        if (!empty($decoded['saveMessages']) && is_array($decoded['saveMessages'])) {
            $this->logger->info(
                'LOGA splitshift: ' . implode(', ', $decoded['saveMessages']),
                'SplitCreator'
            );
        }
        if (!empty($decoded['warningMessages']) && is_array($decoded['warningMessages'])) {
            $this->logger->info(
                'LOGA splitshift warnings: ' . implode(', ', $decoded['warningMessages']),
                'SplitCreator'
            );
        }

        return [
            'success'  => true,
            'response' => $decoded,
        ];
    }

    /** Build the LOGA person reference used by REST payloads. */
    private static function person(string $pnr): array {
        return [
            'man'    => LOGA_MANDANT,
            'ak'     => LOGA_MANDANT,
            'pnr'    => $pnr,
            'vertnr' => 1,
        ];
    }

    /** Normalize a time value ("08:30", "08:30:00", "08:30:00.000") to "HH:MM". */
    private static function clockTime(?string $value, string $label): string {
        $raw = trim((string)$value);
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2}(?:\.\d+)?)?$/', $raw, $m)) {
            throw new \InvalidArgumentException("Split {$label} time is missing or invalid: " . ($value ?? 'null'));
        }
        $hour   = (int)$m[1];
        $minute = (int)$m[2];
        if ($hour > 23 || $minute > 59) {
            throw new \InvalidArgumentException("Split {$label} time is out of range: {$raw}");
        }
        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * Ask LOGA to validate the plan change for the concrete owner/date.
     *
     * Captured from the browser directly before the split request.
     */
    private function checkApprovals(string $ownerPnr, string $date, string $contextRoleId): void {
        $yearMonth = substr($date, 0, 7);
        $from = $yearMonth . '-01';
        $to   = date('Y-m-t', strtotime($from));

        $payload = [
            'clientContext' => [
                'interval'      => ['dateFrom' => $from, 'dateTo' => $to],
                'countryNls'    => LOGA_COUNTRY_NLS,
                'man'           => LOGA_MANDANT,
                'contextRoleId' => $contextRoleId,
            ],
            'objektPath' => LOGA_OBJEKT_PATH,
            'person'     => self::person($ownerPnr),
            'date'       => $date,
        ];

        try {
            $response = $this->client->apiRequest('private/api/spepdatachangeservice/checkapprovals', $payload);
            $this->logger->debug(
                'checkapprovals ' . $date . ' → ' . json_encode($response),
                'SplitCreator'
            );
        } catch (\Throwable $e) {
            // Non-fatal: the split call itself is still attempted.
            $this->logger->info(
                'checkapprovals failed for ' . $date . ': ' . $e->getMessage(),
                'SplitCreator'
            );
        }
    }
}
