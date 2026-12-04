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
use Office365\Runtime\Auth\UserCredentials;
use Office365\SharePoint\ClientContext;

\define('APP_NAME', 'Pohoda RaiffeisenBank Statements');

require_once '../vendor/autoload.php';

/**
 * Get today's Statements list.
 */
$options = getopt('o:e:', ['output:', 'environment:']);
Shared::init(
    [
        'OFFICE365_TENANT', 'OFFICE365_PATH', 'OFFICE365_SITE',
        'POHODA_URL', 'POHODA_USERNAME', 'POHODA_PASSWORD', 'POHODA_ICO',
        'CERT_FILE', 'CERT_PASS', 'XIBMCLIENTID', 'ACCOUNT_NUMBER',
        'DB_CONNECTION', 'DB_HOST', 'DB_PORT',
        'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
    ],
    \array_key_exists('environment', $options) ? $options['environment'] : (\array_key_exists('e', $options) ? $options['e'] : '../.env'),
);
$destination = \array_key_exists('o', $options) ? $options['o'] : (\array_key_exists('output', $options) ? $options['output'] : Shared::cfg('RESULT_FILE', 'php://stdout'));

$certValid = PohodaBankClient::checkCertificate(Shared::cfg('CERT_FILE'), Shared::cfg('CERT_PASS'));
$engine = new Statementor(Shared::cfg('ACCOUNT_NUMBER'));
$engine->setScope(Shared::cfg('IMPORT_SCOPE', 'last_month'));

if (Shared::cfg('STATEMENT_LINE')) {
    $engine->setStatementLine(Shared::cfg('STATEMENT_LINE'));
}

if (Shared::cfg('APP_DEBUG', false)) {
    $engine->logBanner($engine->getAccount().' '.$engine->getCurrencyCode(), ' Scope: '.$engine->scope.' Line: '.$engine->statementLine);
}

$exitcode = $certValid ? 0 : 1;
$fileUrls = [];
$report = [
    'certificate_valid' => $certValid,
    'raiffeisenbank' => ['pdf' => [], 'xml' => []],
    'sharepoint' => ['pdf' => [], 'xml' => []],
    'pohoda' => [],
    'pohodaSQL' => [],
    'messages' => [],
];

if (!$certValid) {
    $engine->addStatusMessage(_('Certificate validation failed. Skipping statement processing.'), 'error');
    $report['error'] = 'Invalid certificate';
} else {
    $engine->addStatusMessage('stage 1/6: Download PDF Statements from Raiffeisen Bank account '.$engine->getAccount(), 'debug');

    try {
        $pdfStatements = $engine->downloadPDF();

        if ($pdfStatements === null || $pdfStatements === false || empty($pdfStatements)) {
            $errorMessage = PohodaBankClient::detectAuthError($engine->getStatusMessages());

            if ($errorMessage !== null || $pdfStatements === null || $pdfStatements === false) {
                $report['raiffeisenbank']['pdf'] = 'download failed';
                $report['message'] = $errorMessage ?? 'PDF download failed - authentication or certificate error';
                $pdfStatements = [];

                if ($exitcode === 0) {
                    $exitcode = 401; // Certificate or auth issue
                }
            } else {
                $report['raiffeisenbank']['pdf'] = array_values($pdfStatements);
            }
        } else {
            $report['raiffeisenbank']['pdf'] = array_values($pdfStatements);
        }
    } catch (\VitexSoftware\Raiffeisenbank\ApiException $exc) {
        $engine->addStatusMessage($exc->getMessage(), 'error');
        $report = PohodaBankClient::applyRaiffeisenbankApiException($report, $exc);
        $report['raiffeisenbank']['pdf'] = 'download failed';
        $pdfStatements = [];

        $apiExitCode = $exc->getCode();

        if (!$apiExitCode) {
            if (preg_match('/cURL error ([0-9]*):/', $report['message'], $codeRaw)) {
                $apiExitCode = (int) $codeRaw[1];
            } else {
                $apiExitCode = 1;
            }
        }

        if ($apiExitCode === 429) {
            $apiExitCode = 174; // "Too many requests. Rate limit exceeded." per the .multiflexi.app.json manifest
        }

        // Only update exit code if not already set or if new error is more severe
        if ($exitcode === 0 || $apiExitCode > 0) {
            $exitcode = $apiExitCode;
        }
    } catch (\Exception $exc) {
        $engine->addStatusMessage($exc->getMessage(), 'error');
        $report['raiffeisenbank']['pdf'] = 'download failed';
        $report['message'] = $exc->getMessage();
        $pdfStatements = [];

        if ($exitcode === 0) {
            $exitcode = 1;
        }
    }

    try {
        $engine->addStatusMessage('stage 2/6: Download XML Statements from Raiffeisen Bank account '.$engine->getAccount(), 'debug');
        $xmlStatements = $engine->downloadXML();

        if ($xmlStatements === null || $xmlStatements === false || empty($xmlStatements)) {
            $xmlErrorMessage = PohodaBankClient::detectAuthError($engine->getStatusMessages());

            if ($xmlErrorMessage !== null || $xmlStatements === null || $xmlStatements === false) {
                $report['raiffeisenbank']['xml'] = 'download failed';
                $report['message'] = $xmlErrorMessage ?? 'XML download failed - authentication or certificate error';
                $xmlStatements = false;

                if ($exitcode === 0) {
                    $exitcode = 401; // Certificate or auth issue
                }
            } else {
                $report['raiffeisenbank']['xml'] = array_values($xmlStatements);
            }
        } else {
            $report['raiffeisenbank']['xml'] = array_values($xmlStatements);
        }
    } catch (\VitexSoftware\Raiffeisenbank\ApiException $exc) {
        $engine->addStatusMessage($exc->getMessage(), 'error');
        $report = PohodaBankClient::applyRaiffeisenbankApiException($report, $exc);
        $report['raiffeisenbank']['xml'] = 'download failed';

        $apiExitCode = $exc->getCode();

        if (!$apiExitCode) {
            if (preg_match('/cURL error ([0-9]*):/', $report['message'], $codeRaw)) {
                $apiExitCode = (int) $codeRaw[1];
            } else {
                $apiExitCode = 1;
            }
        }

        if ($apiExitCode === 429) {
            $apiExitCode = 174; // "Too many requests. Rate limit exceeded." per the .multiflexi.app.json manifest
        }

        // Only update exit code if not already set or if new error is more severe
        if ($exitcode === 0 || $apiExitCode > 0) {
            $exitcode = $apiExitCode;
        }

        $xmlStatements = false;
    } catch (\Exception $exc) {
        $engine->addStatusMessage($exc->getMessage(), 'error');
        $report['raiffeisenbank']['xml'] = 'download failed';
        $report['message'] = $exc->getMessage();
        $xmlStatements = false;

        if ($exitcode === 0) {
            $exitcode = 1;
        }
    }

    $engine->addStatusMessage('stage 3/6: Upload PDF and XML Statements to SharePoint', 'debug');

    if ($pdfStatements || $xmlStatements) {
        sleep(5);
        $pdfStatements = $engine->getPdfStatements();

        $uploadXmlToSharepoint = Shared::cfg('SHAREPOINT_UPLOAD_XML', 'true') !== 'false';
        $xmlOffice365Path = Shared::cfg('OFFICE365_PATH_XML', '') ?: Shared::cfg('OFFICE365_PATH');

        if ($uploadXmlToSharepoint && rtrim((string) $xmlOffice365Path, '/') === rtrim((string) Shared::cfg('OFFICE365_PATH'), '/')) {
            $engine->addStatusMessage(_('OFFICE365_PATH_XML is not set (or equals OFFICE365_PATH): XML statements will be stored in the same SharePoint folder as the PDFs'), 'warning');
        }

        if (Shared::cfg('OFFICE365_USERNAME', false) && Shared::cfg('OFFICE365_PASSWORD', false)) {
            // Legacy user credential flow, untouched by the ACS retirement -
            // still goes through classic SharePoint REST (_api/web/...).
            $credentials = new UserCredentials(Shared::cfg('OFFICE365_USERNAME'), Shared::cfg('OFFICE365_PASSWORD'));
            $engine->addStatusMessage('Using OFFICE365_USERNAME '.Shared::cfg('OFFICE365_USERNAME').' and OFFICE365_PASSWORD', 'debug');
            $ctx = (new ClientContext('https://'.Shared::cfg('OFFICE365_TENANT').'.sharepoint.com/sites/'.Shared::cfg('OFFICE365_SITE')))->withCredentials($credentials);
            $resetAuth = static function () use ($ctx, $credentials): void {
                $ctx->withCredentials($credentials);
            };
            $targetFolder = $ctx->getWeb()->getFolderByServerRelativeUrl(Shared::cfg('OFFICE365_PATH'));
            $engine->addStatusMessage('ServiceRootUrl: '.$ctx->getServiceRootUrl(), 'debug');

            $doUploadToFolder = static function (\Office365\SharePoint\Folder $folder, string $uploadAs, string $contents) use ($ctx, $resetAuth): string {
                return PohodaBankClientOffice::withSharePointRetry($ctx, $resetAuth, static function ($ctx) use ($folder, $uploadAs, $contents) {
                    $uploadFile = $folder->uploadFile($uploadAs, $contents);
                    $ctx->executeQuery();

                    return $ctx->getBaseUrl().'/_layouts/15/download.aspx?SourceUrl='.urlencode($uploadFile->getServerRelativeUrl());
                });
            };
            $doUpload = static function (string $uploadAs, string $contents) use ($doUploadToFolder, $targetFolder): string {
                return $doUploadToFolder($targetFolder, $uploadAs, $contents);
            };

            if ($xmlOffice365Path === Shared::cfg('OFFICE365_PATH')) {
                $doUploadXml = $doUpload;
            } else {
                $xmlTargetFolder = $ctx->getWeb()->getFolderByServerRelativeUrl($xmlOffice365Path);
                $doUploadXml = static function (string $uploadAs, string $contents) use ($doUploadToFolder, $xmlTargetFolder): string {
                    return $doUploadToFolder($xmlTargetFolder, $uploadAs, $contents);
                };
            }
        } else {
            // Client-id/secret (app-only) case goes through Microsoft Graph,
            // not classic SharePoint REST - see PohodaBankClientOffice's
            // class docblock for why (client-secret tokens are
            // unconditionally rejected by _api/web/... regardless of
            // permissions granted, "Unsupported app only token.").
            $engine->addStatusMessage('Using Microsoft Graph API (Entra ID v2 app-only) with OFFICE365_CLIENTID '.Shared::cfg('OFFICE365_CLIENTID'), 'debug');
            $graph = PohodaBankClientOffice::buildGraphClient(
                Shared::cfg('OFFICE365_TENANT'),
                Shared::cfg('OFFICE365_SITE'),
                Shared::cfg('OFFICE365_CLIENTID'),
                Shared::cfg('OFFICE365_CLSECRET'),
            );
            $path = Shared::cfg('OFFICE365_PATH');
            $permanentLink = Shared::cfg('SHAREPOINT_PERMANENT_LINK', 'true') !== 'false';
            $linkType = Shared::cfg('SHAREPOINT_LINK_TYPE', 'view');
            $linkScope = Shared::cfg('SHAREPOINT_LINK_SCOPE', 'organization');

            $doUploadTo = static function (string $targetPath, string $uploadAs, string $contents) use ($graph, $permanentLink, $linkType, $linkScope): string {
                $uploaded = $graph->uploadFile($targetPath, $uploadAs, $contents);

                if ($permanentLink) {
                    return $graph->createShareLink((string) $uploaded['id'], $linkType, $linkScope);
                }

                return (string) $uploaded['webUrl'];
            };
            $doUpload = static function (string $uploadAs, string $contents) use ($doUploadTo, $path): string {
                return $doUploadTo($path, $uploadAs, $contents);
            };
            $doUploadXml = static function (string $uploadAs, string $contents) use ($doUploadTo, $xmlOffice365Path): string {
                return $doUploadTo($xmlOffice365Path, $uploadAs, $contents);
            };
        }

        foreach ($pdfStatements as $filename) {
            $uploadAs = Statementor::statementFilename($filename);

            // Extract the date from the filename
            preg_match('/\d{4}-\d{2}-\d{2}/', $uploadAs, $dateMatches);
            $statementDate = $dateMatches[0] ?? '';

            try {
                $uploaded = $doUpload($uploadAs, file_get_contents($filename));
                $engine->addStatusMessage(_('Uploaded').': '.$uploaded, 'success');
                $report['sharepoint']['pdf'][$uploadAs] = $uploaded;
                $fileUrls[$uploadAs] = $uploaded;
                $dayUrls[$statementDate][$uploadAs] = $uploaded;
            } catch (\Exception $exc) {
                $errorMessage = PohodaBankClientOffice::describeRequestException($exc, 'SharePoint PDF upload of '.$uploadAs);
                $report['sharepoint']['pdf'][$uploadAs] = ['error' => $errorMessage, 'httpCode' => $exc->getCode()];
                $engine->addStatusMessage($errorMessage, 'error');

                if ($exitcode === 0) {
                    $exitcode = 1;
                }
            }
        }

        if ($uploadXmlToSharepoint) {
            foreach ($xmlStatements ?: [] as $filename) {
                $uploadAs = Statementor::statementFilename($filename);

                try {
                    $uploaded = $doUploadXml($uploadAs, file_get_contents($filename));
                    $engine->addStatusMessage(_('Uploaded').': '.$uploaded, 'success');
                    $report['sharepoint']['xml'][$uploadAs] = $uploaded;
                } catch (\Exception $exc) {
                    $errorMessage = PohodaBankClientOffice::describeRequestException($exc, 'SharePoint XML upload of '.$uploadAs);
                    $report['sharepoint']['xml'][$uploadAs] = ['error' => $errorMessage, 'httpCode' => $exc->getCode()];
                    $engine->addStatusMessage($errorMessage, 'error');

                    if ($exitcode === 0) {
                        $exitcode = 1;
                    }
                }
            }
        } else {
            $engine->addStatusMessage(_('XML statement upload to SharePoint disabled (SHAREPOINT_UPLOAD_XML=false)'), 'info');
            $report['sharepoint']['xml'] = 'disabled';
        }
    } else {
        if (null === $pdfStatements) {
            $engine->addStatusMessage(_('Error obtaining PDF statements'), 'error');

            if ($exitcode === 0) {
                $exitcode = 2;
            }
        } else {
            // The bank did not deliver the expected statement: the app's purpose is not fulfilled
            // and the operator must be notified, so this is a failure, not a success.
            $engine->addStatusMessage(_('No PDF statements obtained'), 'error');

            if ($exitcode === 0) {
                $exitcode = 5;
            }
        }
    }

    if ($xmlStatements) {
        try {
            $mServerOnline = $engine->isOnline();
        } catch (\mServer\HttpException $exc) {
            $mServerOnline = false;
        }

        if ($mServerOnline) {
            $engine->addStatusMessage('stage 4/6: Import XML Statements to Pohoda via mServer', 'debug');
            $inserted = $engine->import(Shared::cfg('POHODA_BANK_IDS', ''));

            $report['pohoda'] = $inserted;

            $report['messages'] = array_merge($report['messages'], $engine->getMessages());

            if ($engine->getExitCode() && $exitcode === 0) {
                $exitcode = $engine->getExitCode();
            }

            if ($inserted) {
                $engine->addStatusMessage('stage 5/6: Attach SharePoint PDF link to imported Pohoda bank records', 'debug');

                if ($fileUrls) {
                    $engine->addStatusMessage(sprintf(_('Attaching sharepoint links to %d Pohoda bank records via mServer'), \count($inserted)), 'debug');

                    foreach ($inserted as $refId => $importInfo) {
                        if (!isset($importInfo['details']) || !\is_array($importInfo['details'])) {
                            if (!empty($importInfo['duplicate'])) {
                                $engine->addStatusMessage(sprintf(_('Skipping SharePoint attach for %s: already imported (duplicate)'), $refId), 'debug');
                            } else {
                                $engine->addStatusMessage(sprintf(_('Skipping import %s: missing details'), $refId), 'warning');
                            }

                            continue;
                        }

                        $pohodaId = $importInfo['details']['id'];
                        $dateStatement = $importInfo['details']['date'];

                        if (\array_key_exists($dateStatement, $dayUrls)) {
                            $filename = key($dayUrls[$dateStatement]);
                            $sharepointUri = current($dayUrls[$dateStatement]);

                            $result = $engine->attachSharepointUrl((int) $pohodaId, $sharepointUri, basename($filename));
                            $engine->addStatusMessage(sprintf('#%d: %s 👉 %s', $refId, $pohodaId, $sharepointUri), $result ? 'success' : 'error');
                            $report['pohodaSQL'][$refId]['status'] = $result ? 'success' : 'failed';
                            $report['pohodaSQL'][$refId]['linkedTo'] = $pohodaId;

                            if (!$result && $exitcode === 0) {
                                $exitcode = 4;
                            }
                        } else {
                            $engine->addStatusMessage(sprintf(_('No fresh statement for %s was uploaded to Sharepoint; Skipping attachment'), $dateStatement), 'warning');
                        }
                    }
                } else {
                    $engine->addStatusMessage(_('No statements uploaded to Sharepoint; Skipping attachment'), 'warning');
                }
            } else {
                $engine->addStatusMessage(_('Empty statement(s)'), 'warning');
            }
        } else {
            $mServerOfflineReason = PohodaBankClient::describeMServerOfflineReason($engine, Shared::cfg('POHODA_URL'));
            $engine->addStatusMessage($mServerOfflineReason, 'error');
            $report['pohoda'] = ['error' => $mServerOfflineReason];
            $report['message'] = $mServerOfflineReason;

            if ($exitcode === 0) {
                $exitcode = 3;
            }
        }
    } else {
        if (\is_array($xmlStatements)) {
            // XML is required for the Pohoda import: without it no bank movements are imported.
            $engine->addStatusMessage(_('No XML statements obtained'), 'error');

            if ($exitcode === 0) {
                $exitcode = 6;
            }
        } else {
            $engine->addStatusMessage(_('Error Obtaining XML statements'), 'error');

            if ($exitcode === 0) {
                $exitcode = 3;
            }
        }
    }
}

$engine->addStatusMessage('stage 6/6: saving report', 'debug');

$report['exitcode'] = $exitcode;
$written = file_put_contents($destination, json_encode($report, Shared::cfg('DEBUG') ? \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE : 0));
$engine->addStatusMessage(sprintf(_('Saving result to %s'), $destination), $written ? 'success' : 'error');

exit($exitcode);
