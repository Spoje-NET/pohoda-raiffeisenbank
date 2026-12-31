<?php

declare(strict_types=1);

/**
 * This file is part of the PohodaRaiffeisenbank package
 *
 * https://github.com/Spoje-NET/pohoda-raiffeisenbank
 *
 * (c) Spoje.Net IT s.r.o. <https://spojenet.cz>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Pohoda\RaiffeisenBank;

use Ease\Shared;

/**
 * Description of ApiClient.
 *
 * @author vitex
 */
abstract class PohodaBankClient extends \mServer\Bank
{
    /**
     * Exit code for authentication / certificate related issues.
     */
    public const EXIT_AUTH = 145; // 401 % 256

    /**
     * Exit code for Pohoda accounting-unit (IČO) mismatch: the dataPack's
     * configured company does not match the accounting unit served by the
     * target mServer instance/credentials.
     */
    public const EXIT_UNIT_MISMATCH = 153; // 409 % 256 (Conflict: wrong accounting unit)

    /**
     * Exit code for mServer HTTP-level failures without a parseable error
     * message (e.g. 403 Forbidden with an empty body): mServer refused the
     * import request itself, so nothing could be imported.
     */
    public const EXIT_MSERVER = 3; // Error accessing Pohoda mServer

    /**
     * DateTime Formating eg. 2021-08-01T10:00:00.0Z.
     */
    public static string $dateTimeFormat = 'Y-m-d\\TH:i:s.0\\Z';

    /**
     * DateTime Formating eg. 2021-08-01T10:00:00.0Z.
     */
    public static string $dateFormat = 'Y-m-d';
    public string $currency;
    public array $messages = [];
    protected \DateTime $since;
    protected \DateTime $until;
    protected string $bankIDS;
    private int $exitCode = 0;

    /**
     * @var null|array{0: string, 1: string} user and password the client was set up with
     */
    private ?array $primaryCredentials = null;
    private bool $secondaryMissingReported = false;

    /**
     * Transaction Handler.
     *
     * @param string                $bankAccount Account Number
     * @param array<string, string> $options
     */
    public function __construct(string $bankAccount, $options = [])
    {
        parent::__construct(null, $options);
        $this->setDataValue('account', $bankAccount);
        $this->userAgent(Shared::AppName().'_'.Shared::AppVersion().' '.$this->userAgent());
        $this->defaultHttpHeaders['STW-Application'] = Shared::AppName().' '.Shared::AppVersion();
    }

    /**
     * Source Identifier.
     *
     * @return string
     */
    public function sourceString()
    {
        return substr(__FILE__.'@'.gethostname(), -50);
    }

    /**
     * Try to check certificate.
     *
     * @param string $certFile path to certificate
     * @param string $password
     */
    public static function checkCertificate($certFile, $password): bool
    {
        return self::checkCertificatePresence($certFile) && self::checkCertificatePassword($certFile, $password);
    }

    /**
     * Try to check certificate readability.
     *
     * @param string $certFile path to certificate
     */
    public static function checkCertificatePresence($certFile): bool
    {
        if ((file_exists($certFile) === false) || (is_readable($certFile) === false)) {
            fwrite(\STDERR, 'Cannot read specified certificate file: '.$certFile.\PHP_EOL);

            // Detailed diagnostics
            if (!file_exists($certFile)) {
                fwrite(\STDERR, 'Error: File does not exist'.\PHP_EOL);

                // Check if parent directory exists
                $dirname = \dirname($certFile);

                if (file_exists($dirname)) {
                    fwrite(\STDERR, 'Parent directory exists: '.$dirname.\PHP_EOL);

                    // List similar files in the directory
                    $files = glob($dirname.'/*.{p12,pfx,pem,crt}', \GLOB_BRACE);

                    if ($files) {
                        fwrite(\STDERR, 'Certificate files found in directory: '.implode(', ', array_map('basename', $files)).\PHP_EOL);
                    }
                } else {
                    fwrite(\STDERR, 'Error: Parent directory does not exist: '.$dirname.\PHP_EOL);
                }
            } else {
                fwrite(\STDERR, 'File exists but is not readable'.\PHP_EOL);

                // Show file permissions
                $perms = fileperms($certFile);
                fwrite(\STDERR, 'File permissions: '.substr(sprintf('%o', $perms), -4).\PHP_EOL);

                // Show owner and group (POSIX extension may be missing)
                if (\function_exists('posix_getpwuid') && \function_exists('posix_getgrgid')) {
                    $ownerInfo = posix_getpwuid(fileowner($certFile));
                    $groupInfo = posix_getgrgid(filegroup($certFile));
                    fwrite(\STDERR, 'Owner: '.($ownerInfo['name'] ?? 'unknown').' Group: '.($groupInfo['name'] ?? 'unknown').\PHP_EOL);
                }

                // Show current user
                if (\function_exists('posix_geteuid') && \function_exists('posix_getpwuid')) {
                    $euid = posix_geteuid();
                    $currentUserInfo = posix_getpwuid($euid);
                    fwrite(\STDERR, 'Current user: '.($currentUserInfo['name'] ?? 'unknown').' (UID: '.$euid.')'.\PHP_EOL);
                }
            }

            return false;
        }

        return true;
    }
    /**
     * Try to check certificate readability.
     *
     * @param string $certFile path to certificate
     * @param string $password
     */
    public static function checkCertificatePassword($certFile, $password): bool
    {
        $certContent = file_get_contents($certFile);
        $certs = [];

        if (openssl_pkcs12_read($certContent, $certs, $password) === false) {
            $opensslError = openssl_error_string();
            fwrite(\STDERR, 'Cannot read PKCS12 certificate file: '.$certFile.\PHP_EOL);
            fwrite(\STDERR, 'File size: '.\strlen($certContent).' bytes'.\PHP_EOL);

            if ($opensslError) {
                fwrite(\STDERR, 'OpenSSL error: '.$opensslError.\PHP_EOL);
            }

            // Check if password might be empty
            if (empty($password)) {
                fwrite(\STDERR, 'Warning: Certificate password is empty'.\PHP_EOL);
            }

            // Check if it's actually a PKCS12 file
            $fileInfo = finfo_open(\FILEINFO_MIME_TYPE);

            if ($fileInfo) {
                $mimeType = finfo_buffer($fileInfo, $certContent);
                fwrite(\STDERR, 'File MIME type: '.$mimeType.\PHP_EOL);
                finfo_close($fileInfo);
            }

            return false;
        }

        return true;
    }

    /**
     * Prepare processing interval.
     *
     * @throws \Exception
     *
     * @return \DatePeriod Period iterating over days from since to until
     */
    public function setScope(string $scope): \DatePeriod
    {
        switch ($scope) {
            case 'today':
                $this->since = (new \DateTime())->setTime(0, 0);
                $this->until = (new \DateTime())->setTime(23, 59);

                break;
            case 'yesterday':
                $this->since = (new \DateTime('yesterday'))->setTime(0, 0);
                $this->until = (new \DateTime('yesterday'))->setTime(23, 59);

                break;
            case 'current_month':
                $this->since = new \DateTime('first day of this month');
                $this->until = new \DateTime();

                break;
            case 'last_month':
                $this->since = new \DateTime('first day of last month');
                $this->until = new \DateTime('last day of last month');

                break;
            case 'last_two_months':
                $this->since = (new \DateTime('first day of last month'))->modify('-1 month');
                $this->until = (new \DateTime('last day of last month'));

                break;
            case 'previous_month':
                $this->since = new \DateTime('first day of -2 month');
                $this->until = new \DateTime('last day of -2 month');

                break;
            case 'two_months_ago':
                $this->since = new \DateTime('first day of -3 month');
                $this->until = new \DateTime('last day of -3 month');

                break;
            case 'this_year':
                $this->since = new \DateTime('first day of January '.date('Y'));
                $this->until = new \DateTime('last day of December'.date('Y'));

                break;
            case 'January':  // 1
            case 'February': // 2
            case 'March':    // 3
            case 'April':    // 4
            case 'May':      // 5
            case 'June':     // 6
            case 'July':     // 7
            case 'August':   // 8
            case 'September': // 9
            case 'October':  // 10
            case 'November': // 11
            case 'December': // 12
                $this->since = new \DateTime('first day of '.$scope.' '.date('Y'));
                $this->until = new \DateTime('last day of '.$scope.' '.date('Y'));

                break;
            case 'auto':
                $latestRecord = $this->getColumnsFromPohoda(['id', 'lastUpdate'], ['limit' => 1, 'order' => 'lastUpdate@A', 'source' => $this->sourceString(), 'bank' => $this->bankIDS]);

                if (\array_key_exists(0, $latestRecord) && \array_key_exists('lastUpdate', $latestRecord[0])) {
                    $this->since = $latestRecord[0]['lastUpdate'];
                } else {
                    $this->addStatusMessage('Previous record for "auto since" not found. Defaulting to today\'s 00:00', 'warning');
                    $this->since = (new \DateTime())->setTime(0, 0);
                }

                $this->until = new \DateTime(); // Now

                break;

            default:
                if (strstr($scope, '>')) {
                    [$begin, $end] = explode('>', $scope);
                    $this->since = new \DateTime($begin);
                    $this->until = new \DateTime($end);
                } else {
                    if (preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[1-2][0-9]|3[0-1])$/', $scope)) {
                        $this->since = (new \DateTime($scope))->setTime(0, 0);
                        $this->until = (new \DateTime($scope))->setTime(23, 59, 59, 999);

                        break;
                    }

                    throw new \Exception('Unknown scope '.$scope);
                }

                break;
        }

        if ($scope !== 'auto' && $scope !== 'today' && $scope !== 'yesterday') {
            $this->since = $this->since->setTime(0, 0);
            $this->until = $this->until->setTime(23, 59, 59, 999);
        }

        // DatePeriod signature: DatePeriod(DateTimeInterface $start, DateInterval $interval, DateTimeInterface $end)
        return new \DatePeriod($this->since, new \DateInterval('P1D'), $this->until);
    }

    /**
     * Request Identifier.
     *
     * @return string
     */
    public function getxRequestId()
    {
        return $this->getDataValue('account').time();
    }

    /**
     * Obtain Current Currency.
     *
     * @return string
     */
    public function getCurrencyCode()
    {
        return $this->currency;
    }

    /**
     * Choose the mServer user according to the date of the movement being written.
     *
     * Movements from a previous year (December data processed in January) have to
     * be written by POHODA_SECONDARY_USERNAME, all others by the primary user.
     *
     * @param string $date        movement date, starting with the four digit year
     * @param ?int   $currentYear defaults to this year
     */
    public function useCredentialsForDate(string $date, ?int $currentYear = null): void
    {
        $this->primaryCredentials ??= [(string) $this->user, (string) $this->password];
        [$user, $password] = $this->primaryCredentials;
        $year = (int) substr($date, 0, 4);

        if ($year > 0 && $year < ($currentYear ?? (int) date('Y'))) {
            $secondaryUser = (string) Shared::cfg('POHODA_SECONDARY_USERNAME', '');
            $secondaryPassword = (string) Shared::cfg('POHODA_SECONDARY_PASSWORD', '');

            if ($secondaryUser !== '' && $secondaryPassword !== '') {
                if ($this->user !== $secondaryUser) {
                    $this->addStatusMessage(sprintf('Movements from %d are written by the secondary Pohoda user %s', $year, $secondaryUser), 'info');
                }

                [$user, $password] = [$secondaryUser, $secondaryPassword];
            } elseif (!$this->secondaryMissingReported) {
                $this->secondaryMissingReported = true;
                $this->addStatusMessage(sprintf('Movement from %d, but POHODA_SECONDARY_USERNAME or POHODA_SECONDARY_PASSWORD is not set. Using the primary user %s', $year, $user), 'warning');
            }
        }

        $this->user = $user;
        $this->password = $password;
        $this->setAuth();
    }

    /**
     * Is Record with current remoteNumber already present in Pohoda ?
     *
     * @param mixed $transactionId
     */
    public function checkForTransactionPresence($transactionId): bool
    {
        // Always create only one filter condition for the current transactionId

        // The checker has to be the same user the record is going to be written by.
        $checker = new \mServer\Bank(null, ['user' => $this->user, 'password' => $this->password]);
        $checker->userAgent(Shared::AppName().'-'.Shared::AppVersion().' '.$this->userAgent());
        $checker->defaultHttpHeaders['STW-Application'] = Shared::AppName().' '.Shared::AppVersion();

        $filter = "Pozn2 like '%#{$transactionId}#%' ";
        $lrq = $checker->queryFilter($filter, 'TransactionID: '.$transactionId);

        $found = $checker->getListing($lrq);

        // null means the export query failed (e.g. user lacks export rights — error 101).
        // Fall through to import attempt; extId on the bankHeader acts as a secondary guard.
        if ($found === null) {
            $reason = trim((string) $checker->lastCurlResponse);
            $detail = $reason !== '' ? ' mServer response: '.mb_substr($reason, 0, 300) : sprintf(' (no response body, HTTP %s — export rights missing?)', $checker->lastResponseCode ?? 'n/a');
            $this->addStatusMessage('Cannot verify transaction presence, attempting import anyway: '.$transactionId.$detail, 'warning');

            return false;
        }

        return !empty($found);
    }

    public static function intNote2TransactionId(?string $intNote): ?string
    {
        if (empty($intNote)) {
            return null;
        }

        $matches = [];

        if (preg_match('/#(\d+)_(\d+)#/', $intNote, $matches)) { // TODO: Update
            return $matches[1].'_'.$matches[2];
        }

        return null;
    }

    /**
     * Attach a URL (e.g. SharePoint link) to an existing Pohoda Bank record via direct SQL insert.
     *
     * POHODA mServer XML does not support updating bank records (the bank schema has no actionType
     * and the id field is export-only). Direct SQL insert into the DOC table is the only reliable
     * approach.
     *
     * @param int    $pohodaId Pohoda internal document ID (from producedDetails)
     * @param string $url      URL to attach
     * @param string $name     Display name for the attachment
     */
    public function attachSharepointUrl(int $pohodaId, string $url, string $name): bool
    {
        try {
            $doc = new \SpojeNet\PohodaSQL\DOC(null, [
                'dbType' => Shared::cfg('DB_CONNECTION', 'sqlsrv'),
                'server' => Shared::cfg('DB_HOST'),
                'dbLogin' => Shared::cfg('DB_USERNAME'),
                'dbPass' => Shared::cfg('DB_PASSWORD'),
                'database' => Shared::cfg('DB_DATABASE'),
                'port' => Shared::cfg('DB_PORT', '1433'),
            ]);
            $doc->setDataValue('RelAgID', \SpojeNet\PohodaSQL\Agenda::BANK);

            return (bool) $doc->urlAttachment($pohodaId, $url, $name);
        } catch (\Exception $e) {
            $this->addStatusMessage('attachSharepointUrl failed: '.$e->getMessage(), 'error');

            return false;
        }
    }

    /**
     * Insert Transaction to Pohoda.
     *
     * @return array<string, mixed> Imported transaction result details
     */
    public function insertTransactionToPohoda(string $bankIDS = ''): array
    {
        $producedId = '';
        $producedNumber = '';
        $producedAction = '';
        $result = [];
        $transactionId = self::intNote2TransactionId($this->getDataValue('intNote'));

        try {
            $cache = $this->getData();
            $result['id'] = $transactionId;
            $this->reset();

            // TODO: $result = $this->sync();
            if ($bankIDS) {
                $cache['account'] = $bankIDS;
            }

            $this->takeData($cache);

            if ($this->addToPohoda() && $this->commit() && isset($this->response->producedDetails) && \is_array($this->response->producedDetails)) {
                $producedId = $this->response->producedDetails['id'];
                $producedNumber = $this->response->producedDetails['number'];
                $producedAction = $this->response->producedDetails['actionType'];
                $result['details'] = $this->response->producedDetails;
                $result['messages'] = $this->response->messages;
                $this->automaticLiquidation($producedNumber);
                $this->addStatusMessage('Bank #'.$producedId.' '.$producedAction.' '.$producedNumber, 'success'); // TODO: Parse response for docID
                $result['success'] = true;
            } else {
                $resultMessages = $this->messages;

                if (self::isExtIdDuplicateError($resultMessages)) {
                    $result['success'] = true;
                    $result['duplicate'] = true;
                    $result['message'] = 'Already imported (ExtID duplicate): '.($transactionId ?? 'unknown');
                    $this->addStatusMessage('Skipped duplicate transaction (ExtID 121): '.$transactionId, 'warning');
                } else {
                    $result['success'] = false;

                    if (\array_key_exists('error', $resultMessages) && \count($resultMessages['error'])) {
                        foreach ($resultMessages['error'] as $errMsg) {
                            if (self::isUnitMismatchError((string) $errMsg)) {
                                $result['messages'][] = 'error: Pohoda unit mismatch (check POHODA_ICO / mServer company binding): '.$errMsg;
                                $result['unitMismatch'] = true;
                                $this->exitCode = self::EXIT_UNIT_MISMATCH;
                            } else {
                                $result['messages'][] = 'error: '.$errMsg;

                                if ($this->exitCode !== self::EXIT_UNIT_MISMATCH) {
                                    $this->exitCode = 401;
                                }
                            }
                        }
                    } elseif ($this->lastResponseCode === null || $this->lastResponseCode === 0 || $this->lastResponseCode >= 400) {
                        // mServer rejected the request on the HTTP level without
                        // any parseable error message (e.g. 403 Forbidden with an
                        // empty body) — surface it instead of a silent green run.
                        $errMsg = self::describeMServerHttpFailure($this->lastResponseCode, (string) $this->url, (string) $this->lastCurlResponse);
                        $result['messages'][] = 'error: '.$errMsg;
                        $this->addStatusMessage($errMsg, 'error');
                        $this->exitCode = self::EXIT_MSERVER;
                    } else {
                        // No HTTP error and no Pohoda error message, yet no record
                        // was produced — never let this end as a silent success.
                        $errMsg = 'Import failed without a mServer error message (HTTP '.(int) $this->lastResponseCode.')';
                        $result['messages'][] = 'error: '.$errMsg;
                        $this->addStatusMessage($errMsg, 'error');

                        if ($this->exitCode !== self::EXIT_UNIT_MISMATCH) {
                            $this->exitCode = 254;
                        }
                    }
                }
            }
        } catch (\Exception $exc) {
            $producedId = 'n/a';
            $producedNumber = 'n/a';
            $producedAction = 'n/a';
            $result['message'] = $exc->getMessage();
            $result['success'] = false;
            $this->exitCode = $exc->getCode() ?: 254;
        }

        return $result;
    }

    /**
     * Enable automatic liquidation.
     *
     * @see https://www.stormware.cz/schema/version_2/liquidation.xsd for details
     * @see https://www.stormware.cz/xml/samples/version_2/import/Banka/Bank_03_v2.0.xml
     * @see https://github.com/riesenia/pohoda/issues/49
     *
     * @param mixed $producedNumber
     *
     * @return bool
     */
    public function automaticLiquidation($producedNumber)
    {
        /*
          <lqd:automaticLiquidation version="2.0">
          <!-- výběr agendy -->
          <lqd:record>
          <!-- Výběr záznamu z agendy agenda -->
          <!-- budou vybrány pouze záznamy/pohyby v agendě, které mají částku k likvidaci > 0kč a dále splňují podmínku filtru -->
          <ftr:filter>
          <!-- výběr záznamů dle čísla účtu --><!-- <ftr:bankAccount> <typ:id>2</typ:id> <typ:ids>CS</typ:ids> </ftr:bankAccount> -->
          <!-- výběr záznamů dle datum pohybu --><!-- <ftr:dateFrom>2022-12-27</ftr:dateFrom> --><!-- datum od --><!-- <ftr:dateTill>2022-12-31</ftr:dateTill> -->
          <!-- datum do --><!-- výběr záznamů dle nové a změně záznamy/pohybu -->
          <!-- <ftr:lastChanges>2023-01-09T08:30:00</ftr:lastChanges> -->
          <!-- záznamy změněné od zadaného data a času -->
          <!-- <ftr:selectedNumbers> <ftr:number> <typ:numberRequested>KB0010003</typ:numberRequested> </ftr:number> </ftr:selectedNumbers> -->
          <!-- <ftr:bankAccount> <typ:id>3</typ:id> </ftr:bankAccount> -->
          </ftr:filter>
          </lqd:record>
          <!-- Výber pravidla párování dokladů -->
          <lqd:ruleOfPairing>
          <typ:id>1</typ:id>
          <!-- <typ:ids>Výpisy</typ:ids> -->
          </lqd:ruleOfPairing>
          </lqd:automaticLiquidation>

               <ftr:selectedNumbers>
                    <ftr:number>
                      <typ:numberRequested>KB0010003</typ:numberRequested>
                    </ftr:number>
                </ftr:selectedNumbers>


         */

        file_put_contents($this->xmlCache, $this->generateAutomaticLiquidationXML($producedNumber));

        $this->addStatusMessage('Automatic liquidation', 'success');

        $this->setPostFields(file_get_contents($this->xmlCache));

        if ($this->debug) {
            $this->addStatusMessage('validate request by: xmllint --schema '.\dirname(__DIR__, 3).'/vendor/vitexsoftware/pohoda-connector/doc/xsd/data.xsd '.$this->xmlCache.' --noout', 'debug');
        }

        return $this->performRequest('/xml');
    }

    /**
     * Generate XML for automatic liquidation.
     *
     * @param mixed $producedNumber
     *
     * @return string
     */
    public function generateAutomaticLiquidationXML($producedNumber)
    {
        $xmlString = <<<'EOD'
<?xml version="1.0" encoding="Windows-1250"?>
<dat:dataPack xmlns:dat="http://www.stormware.cz/schema/version_2/data.xsd"
              xmlns:lqd="http://www.stormware.cz/schema/version_2/automaticLiquidation.xsd"
              xmlns:ftr="http://www.stormware.cz/schema/version_2/filter.xsd"
              xmlns:typ="http://www.stormware.cz/schema/version_2/type.xsd"
              version="2.0" id="01" ico="
EOD.$this->getCompanyId().<<<'EOD'
" application="Tisk" note="aut. livkidace dokladů tisk z programu Pohoda">
</dat:dataPack>
EOD;

        $xml = new \SimpleXMLElement($xmlString);

        $dataPackItem = $xml->addChild('dat:dataPackItem');
        $dataPackItem->addAttribute('version', '2.0');
        $dataPackItem->addAttribute('id', '001');

        $automaticLiquidation = $dataPackItem->addChild('automaticLiquidation', null, 'http://www.stormware.cz/schema/version_2/automaticLiquidation.xsd');
        $automaticLiquidation->addAttribute('version', '2.0');

        $record = $automaticLiquidation->addChild('record', null, 'http://www.stormware.cz/schema/version_2/automaticLiquidation.xsd');

        $filter = $record->addChild('filter', null, 'http://www.stormware.cz/schema/version_2/filter.xsd');

        $selectedNumbers = $filter->addChild('selectedNumbers');

        $ftrNumber = $selectedNumbers->addChild('number');

        $numberRequested = $ftrNumber->addChild('numberRequested', $producedNumber, 'http://www.stormware.cz/schema/version_2/type.xsd');

        $ruleOfPairing = $automaticLiquidation->addChild('lqd:ruleOfPairing', null, 'http://www.stormware.cz/schema/version_2/automaticLiquidation.xsd');
        $ruleOfPairing->addChild('id', '1', 'http://www.stormware.cz/schema/version_2/type.xsd');

        return $xml->asXML();
    }

    public function getExitCode(): int
    {
        return $this->exitCode;
    }

    public function getCompanyId(): string
    {
        return Shared::cfg('POHODA_ICO');
    }

    /**
     * Determine whether given message text indicates an authentication error.
     *
     * @param string $text Log or exception message
     *
     * @return bool True if message matches known auth error patterns
     */
    public static function isAuthError(string $text): bool
    {
        $patterns = [
            '/\\b401\\b/i',
            '/UNAUTHORISED/i',
            '/UNAUTHORIZED/i',
            '/Certificate is blocked/i',
            '/Certificate is terminated/i',
            '/invalid certificate/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether given message text indicates the dataPack's accounting
     * unit (IČO) does not match the unit served by the target mServer instance.
     *
     * @param string $text Log or exception message
     *
     * @return bool True if message matches the known "wrong unit" mServer error
     */
    public static function isUnitMismatchError(string $text): bool
    {
        return preg_match('/Tento balíček není určen pro tuto jednotku/iu', $text) === 1;
    }

    /**
     * Build a specific diagnostic message for a failed mServer::isOnline() check.
     *
     * isOnline() only throws on curl-transport failures (connection refused, timeout);
     * an HTTP-level failure (e.g. 500 from an overloaded/restarting mServer instance)
     * just returns false with lastResponseCode/lastCurlResponse left for us to inspect,
     * which otherwise produces an empty "mServer error: " log line.
     *
     * @param \mServer\Client $engine mServer client right after a failed isOnline() call
     * @param string          $url    URL that was probed (POHODA_URL)
     */
    public static function describeMServerOfflineReason(\mServer\Client $engine, string $url): string
    {
        $code = $engine->lastResponseCode;
        $body = trim((string) $engine->lastCurlResponse);
        $curlError = trim((string) $engine->lastCurlError);

        if ($code === null || $code === 0) {
            return sprintf('mServer at %s is unreachable: %s', $url, $curlError !== '' ? $curlError : ($body !== '' ? $body : 'no response received (timeout?)'));
        }

        if ($code !== 200) {
            return sprintf(
                'mServer at %s responded with HTTP %d%s',
                $url,
                $code,
                $body === '' ? ' and an empty body (mServer may be restarting, overloaded, or crashed)' : ': '.mb_substr($body, 0, 300),
            );
        }

        if ($body === '') {
            return sprintf('mServer at %s returned HTTP 200 with an empty body (expected "Response from POHODA mServer")', $url);
        }

        if (!str_contains($body, 'Response from POHODA mServer')) {
            return sprintf('mServer at %s returned HTTP 200 without the expected "Response from POHODA mServer" marker (got: %s)', $url, mb_substr($body, 0, 300));
        }

        return sprintf('mServer at %s: availability check failed for an unknown reason', $url);
    }

    /**
     * Build a diagnostic message for an mServer HTTP-level failure that produced
     * no parseable Pohoda error message (e.g. 403 Forbidden with an empty body).
     *
     * @param null|int $httpCode HTTP status code of the failed request
     * @param string   $url      POHODA_URL that was targeted
     * @param string   $body     raw response body (may be empty)
     *
     * @return string human-readable description of the HTTP-level failure
     */
    public static function describeMServerHttpFailure(?int $httpCode, string $url, string $body): string
    {
        $body = trim($body);

        if ($httpCode === null || $httpCode === 0) {
            return sprintf('mServer at %s: request failed without an HTTP response', $url);
        }

        $message = sprintf(
            'mServer at %s rejected the import with HTTP %d%s',
            $url,
            $httpCode,
            $body === '' ? ' (empty response body)' : ': '.mb_substr($body, 0, 300),
        );

        if ($httpCode === 403) {
            $message .= ' — the user lacks rights to open the accounting unit (check Pohoda user rights / mServer user list)';
        }

        return $message;
    }

    /**
     * Scan an array of status messages (objects or strings) and return first auth error message.
     *
     * @param array<int, mixed> $messages Status messages from engine
     *
     * @return null|string Auth error message if found
     */
    public static function detectAuthError(array $messages): ?string
    {
        foreach ($messages as $msg) {
            $text = null;

            if (\is_object($msg) && isset($msg->body)) {
                $text = (string) $msg->body;
            } elseif (\is_string($msg)) {
                $text = $msg;
            }

            if ($text && self::isAuthError($text)) {
                return $text;
            }
        }

        return null;
    }

    /**
     * Copy a Raiffeisenbank API exception into the JSON report so operators
     * see HTTP status, `error` and `error_description` (e.g. UNAUTHORISED /
     * Certificate is terminated) without reading a stack trace.
     *
     * @param array<string, mixed> $report Existing report payload
     *
     * @return array<string, mixed>
     */
    public static function applyRaiffeisenbankApiException(array $report, \VitexSoftware\Raiffeisenbank\ApiException $exc): array
    {
        $report['message'] = $exc->getMessage();
        $report['http_status'] = $exc->getCode();

        if (preg_match('/HTTP (\d+)\s+([A-Z0-9_]+):\s*(.+)$/', $exc->getMessage(), $matches) === 1) {
            $report['http_status'] = (int) $matches[1];
            $report['error'] = $matches[2];
            $report['error_description'] = $matches[3];
        } else {
            $responseObject = null;

            try {
                $responseObject = $exc->getResponseObject();
            } catch (\Throwable) {
                $responseObject = null;
            }

            if (\is_object($responseObject) && method_exists($responseObject, 'getError') && $responseObject->getError()) {
                $report['error'] = $responseObject->getError();
            }

            if (\is_object($responseObject) && method_exists($responseObject, 'getErrorDescription') && $responseObject->getErrorDescription()) {
                $report['error_description'] = $responseObject->getErrorDescription();
            }
        }

        return $report;
    }

    /**
     * Check whether Pohoda response messages indicate an ExtID duplicate (error code 121).
     *
     * @param array<string, array<string>> $messages
     */
    private static function isExtIdDuplicateError(array $messages): bool
    {
        $candidates = array_merge($messages['error'] ?? [], $messages['warning'] ?? []);

        foreach ($candidates as $msg) {
            $text = (string) $msg;

            if (str_contains($text, '121') || stripos($text, 'extid') !== false || stripos($text, 'duplicit') !== false) {
                return true;
            }
        }

        return false;
    }
}
