<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Talks to punekalimi.jamaatonline.in: logs in via the plain ASP.NET WebForms
 * postback (no headless browser needed), then reuses the resulting session
 * cookies to call the site's public JamaatOnline.asmx SOAP service directly
 * over cURL (the `soap` PHP extension isn't assumed to be available on the
 * shared host, so requests/responses are built and parsed by hand).
 */
class JamaatOnlineClient
{
    // Multi-megabyte ASP.NET pages from the jamaat's shared host can take
    // minutes to stream: the Sabeel due report is ~2.7MB, and the full
    // MumineenList.aspx grid (all HOF + FM, ddlpage=0) is ~9-10MB and has
    // been observed to need 3-6 minutes. Keep this above the observed
    // transfer time; callers that need a tighter overall bound set their own
    // set_time_limit().
    private const HTTP_TIMEOUT_SECONDS = 600;

    // The jamaat host intermittently stops accepting connections for minutes
    // at a time (observed: an 8-minute connect hang on the Faiz report, then
    // normal 3-5s responses moments later). Cap the connect phase separately
    // so a down host fails fast instead of hanging the whole run, and abandon
    // transfers that stall mid-body (a slow-but-moving multi-MB download is
    // still allowed by the much higher total timeout above).
    private const HTTP_CONNECT_TIMEOUT_SECONDS = 20;
    private const HTTP_STALL_BYTES_PER_SECOND = 100;
    private const HTTP_STALL_SECONDS = 30;

    // Transient connect/read failures and 5xx/429 responses are retried with
    // a short backoff; every request this class makes is a read-only query, so
    // resending is safe.
    private const HTTP_MAX_ATTEMPTS = 3;

    private string $baseUrl;
    private string $username;
    private string $password;
    private string $cookieJar;
    private bool $loggedIn = false;

    public function __construct(string $baseUrl, string $username, string $password)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->username = $username;
        $this->password = $password;
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'joc_');

        // Every *DueReport()/*Roster() method below locates its <tbody> with a
        // non-greedy DOTALL regex. PHP's default pcre.backtrack_limit (1,000,000)
        // is comfortably enough for a single member's filtered response, but not
        // for a jamaat-wide unfiltered one: confirmed getSabeelDueReport('', '')
        // against the full ~1180-row report (a ~2.6MB response body) blows the
        // default limit and preg_match() silently returns no match — no warning,
        // no exception, just an empty array back to the caller. Raised here so
        // every regex this class runs gets the same headroom, not just this one
        // call site.
        ini_set('pcre.backtrack_limit', '20000000');
    }

    public function __destruct()
    {
        if (is_file($this->cookieJar)) {
            unlink($this->cookieJar);
        }
    }

    public function login(): void
    {
        $getResp = $this->curl('GET', $this->baseUrl . '/');
        $html = $getResp['body'];

        $viewState = $this->extractHiddenField($html, '__VIEWSTATE');
        $viewStateGenerator = $this->extractHiddenField($html, '__VIEWSTATEGENERATOR');
        $jamaatId = $this->extractHiddenField($html, 'HiddenJamaatID');

        if ($viewState === null) {
            throw new \RuntimeException('Could not find __VIEWSTATE on login page; page layout may have changed.');
        }

        $postFields = [
            '__EVENTTARGET' => 'LinkButtonLogin',
            '__EVENTARGUMENT' => '',
            '__VIEWSTATE' => $viewState,
            '__VIEWSTATEGENERATOR' => $viewStateGenerator ?? '',
            'HiddenJamaatID' => $jamaatId ?? '',
            'TextBoxUserName' => $this->username,
            'TextBoxPassword' => $this->password,
        ];

        $postResp = $this->curl('POST', $this->baseUrl . '/', $postFields);

        // A successful login redirects (302) to FiscalYear_Login.aspx.
        // A failed login re-renders the same page (200) with an error message.
        if ($postResp['status'] !== 302) {
            throw new \RuntimeException(
                'JamaatOnline login failed (expected 302 redirect, got HTTP ' . $postResp['status'] . '). '
                . 'Check the configured username/password.'
            );
        }

        $this->loggedIn = true;
    }

    /**
     * Reads the fiscal-year dropdown on FiscalYear_Login.aspx and returns
     * [id => label], e.g. [20 => '01 Apr 2026 To 31 Mar 2027'].
     * Scraped live each run so newly added years are picked up automatically.
     *
     * @return array<int, string>
     */
    public function getFiscalYears(): array
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/FiscalYear_Login.aspx');
        $html = $resp['body'];

        $years = [];
        if (preg_match('/<select[^>]*name="ddlfiscalyear"[^>]*>(.*?)<\/select>/is', $html, $selectMatch)) {
            if (preg_match_all('/<option[^>]*value="(\d+)"[^>]*>([^<]*)</i', $selectMatch[1], $optionMatches, PREG_SET_ORDER)) {
                foreach ($optionMatches as $opt) {
                    $years[(int) $opt[1]] = trim($opt[2]);
                }
            }
        }

        if ($years === []) {
            throw new \RuntimeException('Could not find any fiscal years in ddlfiscalyear on FiscalYear_Login.aspx.');
        }

        return $years;
    }

    /**
     * Calls a JamaatOnline.asmx SOAP operation and returns the raw string
     * result (the *Result element's text content — the service wraps every
     * response as a plain string, whose actual JSON/XML shape varies by
     * operation and is inspected separately, see scripts/explore.php).
     *
     * @param array<string, scalar> $params
     */
    public function callOperation(string $operation, array $params = []): string
    {
        $this->assertLoggedIn();

        $paramXml = '';
        foreach ($params as $name => $value) {
            $paramXml .= sprintf('<%s>%s</%s>', $name, htmlspecialchars((string) $value, ENT_XML1), $name);
        }

        $envelope = '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" '
            . 'xmlns:xsd="http://www.w3.org/2001/XMLSchema" '
            . 'xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<soap:Body>'
            . '<' . $operation . ' xmlns="http://tempuri.org/">' . $paramXml . '</' . $operation . '>'
            . '</soap:Body>'
            . '</soap:Envelope>';

        $resp = $this->curl(
            'POST',
            $this->baseUrl . '/JamaatOnline.asmx',
            null,
            [
                'Content-Type: text/xml; charset=utf-8',
                'SOAPAction: "http://tempuri.org/' . $operation . '"',
            ],
            $envelope
        );

        if ($resp['status'] !== 200) {
            throw new \RuntimeException("SOAP call to $operation failed with HTTP {$resp['status']}: {$resp['body']}");
        }

        $resultTag = $operation . 'Result';
        if (preg_match('/<' . preg_quote($resultTag, '/') . '[^>]*>(.*?)<\/' . preg_quote($resultTag, '/') . '>/is', $resp['body'], $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_XML1);
        }

        // Some operations (e.g. GetMumineenDetailByID) return an untyped/complex
        // result rather than a plain string — hand back the raw SOAP body so the
        // caller can inspect it.
        return $resp['body'];
    }

    /**
     * Completes the second half of login: FiscalYear_Login.aspx must be
     * submitted (selecting a year) before the session is fully initialized —
     * confirmed required for family-lookup pages (MumineenProfile.aspx 500s
     * without it) even though some SOAP calls work without this step.
     */
    public function selectFiscalYear(int $yearId): void
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/FiscalYear_Login.aspx');
        $fields = HtmlForm::extractFields($resp['body']);
        $fields['__EVENTTARGET'] = 'LinkButtonLogin';
        $fields['__EVENTARGUMENT'] = '';
        $fields['ddlfiscalyear'] = (string) $yearId;

        $postResp = $this->curl('POST', $this->baseUrl . '/FiscalYear_Login.aspx', $fields);
        if ($postResp['status'] !== 302) {
            throw new \RuntimeException(
                "Fiscal year selection failed (expected 302 redirect, got HTTP {$postResp['status']})."
            );
        }
    }

    /**
     * Calls a JamaatOnline.asmx operation via the JSON ScriptService calling
     * convention (POST /JamaatOnline.asmx/{operation}, application/json body)
     * rather than classic SOAP/XML. Several operations (GetSabeelMemberDetail,
     * GetSabeelPaymentDetail, GetMumineenDetailByID, checkSabeelDetail, ...)
     * crash over classic SOAP with an anonymous-type XML serialization bug in
     * the server's own code — confirmed via the *same* operations working
     * cleanly when called this way instead, since JSON serialization doesn't
     * have XmlSerializer's parameterless-constructor restriction.
     *
     * @param array<string, scalar> $params
     * @return mixed The decoded `.d` payload (shape varies by operation).
     */
    public function callJsonOperation(string $operation, array $params = [])
    {
        $this->assertLoggedIn();

        $resp = $this->curl(
            'POST',
            $this->baseUrl . '/JamaatOnline.asmx/' . $operation,
            null,
            ['Content-Type: application/json; charset=utf-8'],
            json_encode($params, JSON_THROW_ON_ERROR)
        );

        if ($resp['status'] !== 200) {
            throw new \RuntimeException("JSON call to $operation failed with HTTP {$resp['status']}: {$resp['body']}");
        }

        $decoded = json_decode($resp['body'], true);
        if (!is_array($decoded) || !array_key_exists('d', $decoded)) {
            throw new \RuntimeException("JSON call to $operation returned an unexpected shape: {$resp['body']}");
        }

        return $decoded['d'];
    }

    /**
     * Returns every member the Sabeel search grid can list, keyed by Member ID —
     * used to discover which members hold their own Sabeel account. With every
     * filter left blank this returns the whole jamaat roster; passing $itsNo or
     * $sabeelNo narrows the search server-side (much cheaper than scanning the
     * full roster client-side when only one member is wanted). The site's own
     * rendering repeats each row several times (confirmed: querying a single
     * known SabeelNo already came back with the same member 4x), so rows are
     * deduped by Member ID as they're parsed.
     *
     * @return array<int, array{itsNo: string, fullName: string}>
     */
    public function getSabeelMemberRoster(string $itsNo = '', string $sabeelNo = ''): array
    {
        $html = $this->callOperation('GetSabeelMember', [
            'Gender' => '', 'FirstName' => '', 'LastName' => '', 'ITSNo' => $itsNo, 'SabeelNo' => $sabeelNo,
        ]);

        $roster = [];
        preg_match_all(
            '/value="(\d+)"\s+onclick="javascript:SabeelClick\(this,\d+\);"[^>]*\/><\/td><td>\d+<\/td><td class="center">(\d+)<\/td><td>([^<]*)<\/td>/',
            $html,
            $matches,
            PREG_SET_ORDER
        );
        foreach ($matches as $m) {
            $roster[(int) $m[1]] = [
                'itsNo' => $m[2],
                'fullName' => trim(html_entity_decode($m[3], ENT_QUOTES)),
            ];
        }

        return $roster;
    }

    /**
     * Full jamaat-wide Mumineen master grid from /Jamaat/MumineenList.aspx
     * (ALL HOF + FM, ~2,700 rows). Unlike getSabeelMemberRoster(), which only
     * lists Sabeel-linked accounts (~1,200), this is the authoritative list of
     * every member along with their HOF/FM type, HOF ITS, mobile, address and age.
     *
     * Requires selectFiscalYear() first.
     *
     * @return array<int, array{itsNo: string, fullName: string, mobile: string, memberType: string, hofIts: string, address: string, age: int|null, mohallaName: string, isActive: bool}>
     */
    public function getMumineenFullList(string $gender = 'All'): array
    {
        $this->assertLoggedIn();

        $get = $this->get('/Jamaat/MumineenList.aspx');
        if ($get['status'] !== 200) {
            throw new \RuntimeException("MumineenList.aspx GET failed with HTTP {$get['status']}");
        }

        $fields = HtmlForm::extractFields($get['body']);
        $prefix = 'ctl00$ctl00$JamaatContent$MainContent$';
        $fields[$prefix . 'DropDownListHOF'] = 'All';
        $fields[$prefix . 'DropDownListGender'] = $gender;
        $fields[$prefix . 'ddlmohalla'] = 'Select Mohalla';
        $fields[$prefix . 'ddlpage'] = '0'; // All
        foreach (['TextBoxFirstName', 'TextBoxLastName', 'TextBoxITSNo', 'TextBoxMemberID', 'txtemail', 'txtmobile'] as $name) {
            $fields[$prefix . $name] = '';
        }
        $fields[$prefix . 'ButtonSearch'] = 'Search';

        $post = $this->postForm('/Jamaat/MumineenList.aspx', $fields);
        if ($post['status'] !== 200) {
            throw new \RuntimeException("MumineenList.aspx search failed with HTTP {$post['status']}");
        }

        $start = strpos($post['body'], '<table');
        $end = $start !== false ? strpos($post['body'], '</table>', $start) : false;
        if ($start === false || $end === false) {
            throw new \RuntimeException('MumineenList.aspx response did not contain a results table.');
        }

        preg_match_all('/<tr[^>]*>(.*?)<\/tr>/si', substr($post['body'], $start, $end - $start), $rows);
        $members = [];
        foreach (array_slice($rows[1], 1) as $rowHtml) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/si', $rowHtml, $cells);
            $c = array_map(
                static fn (string $x): string => trim(html_entity_decode(strip_tags($x), ENT_QUOTES)),
                $cells[1]
            );
            if (count($c) < 11 || $c[3] === '' || isset($members[$c[3]])) {
                continue;
            }
            $members[$c[3]] = [
                'itsNo' => $c[3],
                'fullName' => $c[4],
                'mobile' => $c[5],
                'memberType' => strtoupper($c[6]) === 'HOF' ? 'HOF' : 'FM',
                'hofIts' => $c[7],
                'address' => $c[8],
                'age' => preg_match('/^\d+$/', $c[9]) ? (int) $c[9] : null,
                'mohallaName' => $c[10],
                'isActive' => strpos($cells[1][11] ?? '', 'active.png') !== false,
            ];
        }

        return array_values($members);
    }

    /**
     * Fetches a member's profile fields (name, mobile, email, address, ...) via
     * GetMumineenDetailByID's JSON ScriptService call. The operation's top-level
     * FullName field is always blank — confirmed the real data only lives in the
     * "Details" value, a flat "<p>Label :- value</p>" fragment list rather than a
     * proper structured payload.
     *
     * @return array<string, string> Keyed by lowercased label with spaces stripped, e.g. 'fullname', 'email', 'mobile'.
     */
    public function getMumineenDetail(int $memberId): array
    {
        $result = $this->callJsonOperation('GetMumineenDetailByID', ['ID' => $memberId]);

        return $this->parseMumineenDetail($result);
    }

    /**
     * Same as getMumineenDetail(), but for many members at once: every lookup
     * is an independent read-only JSON call, so they're issued in parallel
     * (see curlMany()) instead of one round-trip at a time.
     *
     * @param int[] $memberIds
     * @return array<int, array<string, string>> Keyed by Member ID; a member with no details maps to [].
     */
    public function getMumineenDetails(array $memberIds): array
    {
        $this->assertLoggedIn();

        $requests = [];
        foreach ($memberIds as $i => $memberId) {
            $requests[$i] = [
                'method' => 'POST',
                'url' => $this->baseUrl . '/JamaatOnline.asmx/GetMumineenDetailByID',
                'extraHeaders' => ['Content-Type: application/json; charset=utf-8'],
                'rawBody' => json_encode(['ID' => $memberId], JSON_THROW_ON_ERROR),
            ];
        }

        $details = [];
        foreach ($this->curlMany($requests) as $i => $resp) {
            if ($resp['status'] !== 200) {
                throw new \RuntimeException("JSON call to GetMumineenDetailByID failed with HTTP {$resp['status']}: {$resp['body']}");
            }

            $decoded = json_decode($resp['body'], true);
            if (!is_array($decoded) || !array_key_exists('d', $decoded)) {
                throw new \RuntimeException("JSON call to GetMumineenDetailByID returned an unexpected shape: {$resp['body']}");
            }

            $details[$memberIds[$i]] = $this->parseMumineenDetail($decoded['d']);
        }

        return $details;
    }

    /**
     * @param mixed $result A GetMumineenDetailByID `.d` payload.
     * @return array<string, string> Keyed by lowercased label with spaces stripped.
     */
    private function parseMumineenDetail($result): array
    {
        $details = is_array($result) ? ($result['Details'] ?? '') : '';

        $fields = [];
        preg_match_all('/<p>([^:]+?)\s*:-\s*([^<]*)<\/p>/', (string) $details, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $key = strtolower(str_replace(' ', '', trim($m[1])));
            $fields[$key] = trim(html_entity_decode($m[2], ENT_QUOTES));
        }

        return $fields;
    }

    /**
     * Scrapes SabeelDueReport.aspx — the jamaat office's own authoritative Sabeel
     * dues report — instead of reconstructing outstanding balances from raw
     * per-record ledger calls. That approach was tried first (GetSelectedSabeelMemberDetail
     * + GetSabeelDetail) and confirmed unreliable: GetSabeelDetail only sees the
     * *current* SabeelDetailID's own payment history, missing payments recorded
     * against a now-superseded record from before a grade change (e.g. Sabeel 304's
     * House Sabeel showed a false "due" via that path when the member was actually
     * 2390 in advance — the real advance payment was on record 183, not the current
     * record 1397 that path queried).
     *
     * Requires a login with report-viewing permission — the plain `cronuser` login
     * used for every other operation in this class gets redirected to
     * /Jamaat/Unauthorized.aspx here.
     *
     * With every filter left blank and $includeCredits true, this returns every
     * Sabeel-type line for every member jamaat-wide in one response (confirmed://
     * ~1180 rows, not paginated). The site's own UI hides negative-due (advance/credit)
     * lines unless "All Records (with negative due)" is explicitly selected — pass
     * $includeCredits = true (the default) to see those too; outstanding is negative
     * for an advance/credit, positive when due.
     *
     * @return array<int, array{itsNo: string, fullName: string, mohallaName: string, sabeelType: string, grade: string, sabeelAmount: float, sabeelNo: string, mobile: string, paidTill: string, outstanding: float}>
     */
    public function getSabeelDueReport(string $sabeelNo = '', string $itsNo = '', bool $includeCredits = true): array
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/Jamaat/SabeelDueReport.aspx');
        $fields = HtmlForm::extractFields($resp['body']);
        $fields['ctl00$ctl00$JamaatContent$MainContent$txtsabeelno'] = $sabeelNo;
        $fields['ctl00$ctl00$JamaatContent$MainContent$TextBoxITSNo'] = $itsNo;
        $fields['ctl00$ctl00$JamaatContent$MainContent$ddlfilter'] = $includeCredits ? 'All' : '';
        $fields['ctl00$ctl00$JamaatContent$MainContent$ButtonSearch'] = 'Search';

        $searchResp = $this->curl('POST', $this->baseUrl . '/Jamaat/SabeelDueReport.aspx', $fields);
        if ($searchResp['status'] !== 200) {
            throw new \RuntimeException("SabeelDueReport.aspx search failed with HTTP {$searchResp['status']}.");
        }

        if (!preg_match('/id="[^"]*ReportList[^"]*"[^>]*>.*?<tbody>(.*?)<\/tbody>/is', $searchResp['body'], $tbodyMatch)) {
            return [];
        }

        $rows = [];
        foreach ($this->extractTableRows($tbodyMatch[1]) as $cells) {
            // Column 0 is the row-select checkbox; the report ends with a blank
            // "TOTAL:" summary row (detected via its Paid Till column) that isn't
            // a real Sabeel line.
            if (count($cells) < 12 || $cells[10] === 'TOTAL:') {
                continue;
            }

            $rows[] = [
                'itsNo' => $cells[2],
                'fullName' => $cells[3],
                'mohallaName' => $cells[4],
                'sabeelType' => $cells[5],
                'grade' => $cells[6],
                'sabeelAmount' => (float) str_replace(',', '', $cells[7]),
                'sabeelNo' => $cells[8],
                'mobile' => $cells[9],
                'paidTill' => $cells[10],
                'outstanding' => (float) str_replace(',', '', $cells[11]),
            ];
        }

        return $rows;
    }

    /**
     * Scrapes FaizYealybaseduereport.aspx ("Faiz Yearly Due Report" — Faiz is this
     * jamaat's name for what the system itself calls Niyaz). Unlike Sabeel's due
     * report, this is a running year-by-year ledger — each row also carries the
     * report's own "Previous Due" (what was outstanding going into that year), so
     * the *current* amount owed is the most recent year's Due, split against its
     * own Previous Due — summing every year's Due would double-count the
     * carried-forward balance. Picking that latest-year row is left to the caller
     * (see SabeelReportBuilder), this method only returns the raw rows.
     *
     * A row's Due can go negative even when nothing is actually owed: confirmed
     * against the JamaatOnline Takhmeen Details page for ITS 30373179 (Sabeel 005,
     * 1447-1448) — Paid (128,500) exceeded TakhmeenAmount (90,000) by 38,500, this
     * table's Due read -38,500, yet that detail page reported "Due: No outstanding
     * due" (Total Due: 0.00). The excess is absorbed elsewhere (not this table's
     * concern), not a real Faiz credit — callers should floor a negative Due at 0
     * rather than reporting an advance.
     *
     * Requires the same elevated login as getSabeelDueReport().
     *
     * @return array<int, array{itsNo: string, sabeelNo: string, fullName: string, mohallaName: string, takhmeenYear: string, takhmeenType: string, takhmeenAmount: float, previousDue: float, due: float}>
     */
    public function getFaizDueReport(string $itsNo): array
    {
        return $this->getFaizDueReports($this->fetchFaizDueForm(), [$itsNo])[$itsNo] ?? [];
    }

    /**
     * Fetches the Faiz page's form once, so many members can then be searched
     * against it. The page is only read for its ASP.NET form fields
     * (__VIEWSTATE etc.), which don't depend on the member being searched, so
     * one GET replaces one GET per member (see getFaizDueReports()).
     *
     * @return array<string, string>
     */
    public function fetchFaizDueForm(): array
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/Jamaat/FaizYealybaseduereport.aspx');

        return HtmlForm::extractFields($resp['body']);
    }

    /**
     * Searches the Faiz due report for many ITS numbers in parallel, reusing
     * one already-fetched page form (see fetchFaizDueForm()).
     *
     * @param array<string, string> $form
     * @param string[] $itsNos
     * @return array<string, array<int, array{itsNo: string, sabeelNo: string, fullName: string, mohallaName: string, takhmeenYear: string, takhmeenType: string, takhmeenAmount: float, previousDue: float, due: float}>>
     *   Keyed by the requested ITS No.
     */
    public function getFaizDueReports(array $form, array $itsNos): array
    {
        $this->assertLoggedIn();

        $requests = [];
        foreach ($itsNos as $i => $itsNo) {
            $fields = $form;
            $fields['ctl00$ctl00$JamaatContent$MainContent$txtitsno'] = (string) $itsNo;
            $fields['ctl00$ctl00$JamaatContent$MainContent$ButtonSave'] = 'Search';

            $requests[$i] = [
                'method' => 'POST',
                'url' => $this->baseUrl . '/Jamaat/FaizYealybaseduereport.aspx',
                'postFields' => $fields,
            ];
        }

        $reports = [];
        foreach ($this->curlMany($requests) as $i => $resp) {
            if ($resp['status'] !== 200) {
                throw new \RuntimeException("FaizYealybaseduereport.aspx search failed with HTTP {$resp['status']}.");
            }

            $reports[(string) $itsNos[$i]] = $this->parseFaizDueRows($resp['body']);
        }

        return $reports;
    }

    /**
     * @return array<int, array{itsNo: string, sabeelNo: string, fullName: string, mohallaName: string, takhmeenYear: string, takhmeenType: string, takhmeenAmount: float, previousDue: float, due: float}>
     */
    private function parseFaizDueRows(string $html): array
    {
        if (!preg_match('/<tbody>(.*?)<\/tbody>/is', $html, $tbodyMatch)) {
            return [];
        }

        $rows = [];
        foreach ($this->extractTableRows($tbodyMatch[1]) as $cells) {
            // A real row always has an ITS No; the report's footer/empty rows don't.
            if (count($cells) < 14 || trim($cells[1]) === '') {
                continue;
            }

            $rows[] = [
                'itsNo' => $cells[1],
                'sabeelNo' => $cells[2],
                'fullName' => $cells[3],
                'mohallaName' => $cells[4],
                'takhmeenYear' => $cells[6],
                'takhmeenType' => $cells[7],
                'takhmeenAmount' => (float) str_replace(',', '', $cells[8]),
                'previousDue' => (float) str_replace(',', '', $cells[11]),
                'due' => (float) str_replace(',', '', $cells[13]),
            ];
        }

        return $rows;
    }

    /**
     * Scrapes HoobOutstandingvb.aspx ("Hoob Outstanding Report"). Unlike the Faiz
     * report, this one already lists only the Hoob campaigns ("headers") a member
     * currently has a pending balance on — confirmed: searching one specific Hoob
     * name that's fully paid off returns zero rows, so (unlike Faiz) summing every
     * returned row's due across Hoob headers is safe, they're independent pledges
     * rather than a running per-Hoob ledger. Leaving the Hoob-name filter blank
     * (the default) returns every pending Hoob header for the searched member in
     * one call — don't iterate Hoob names one by one.
     *
     * Requires the same elevated login as getSabeelDueReport(). Leaving $itsNo
     * blank to fetch jamaat-wide is NOT supported here — confirmed it times out
     * (this report is computed live per member, unlike Sabeel's due report).
     *
     * @return array<int, array{hoobName: string, takhmeenYear: string, itsNo: string, fullName: string, sabeelNo: string, mobile: string, email: string, takhmeenAmount: float, due: float}>
     */
    public function getHoobDueReport(string $itsNo): array
    {
        return $this->getHoobDueReports($this->fetchHoobDueForm(), [$itsNo])[$itsNo] ?? [];
    }

    /**
     * Fetches the Hoob page's form once for reuse across many members — see
     * fetchFaizDueForm() for why one GET suffices.
     *
     * @return array<string, string>
     */
    public function fetchHoobDueForm(): array
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/Jamaat/HoobOutstandingvb.aspx');

        return HtmlForm::extractFields($resp['body']);
    }

    /**
     * Searches the Hoob outstanding report for many ITS numbers in parallel,
     * reusing one already-fetched page form (see fetchHoobDueForm()).
     *
     * @param array<string, string> $form
     * @param string[] $itsNos
     * @return array<string, array<int, array{hoobName: string, takhmeenYear: string, itsNo: string, fullName: string, sabeelNo: string, mobile: string, email: string, takhmeenAmount: float, due: float}>>
     *   Keyed by the requested ITS No.
     */
    public function getHoobDueReports(array $form, array $itsNos): array
    {
        $this->assertLoggedIn();

        $requests = [];
        foreach ($itsNos as $i => $itsNo) {
            $fields = $form;
            $fields['ctl00$ctl00$JamaatContent$MainContent$txtitsno'] = (string) $itsNo;
            $fields['ctl00$ctl00$JamaatContent$MainContent$ButtonSearch'] = 'Search';

            $requests[$i] = [
                'method' => 'POST',
                'url' => $this->baseUrl . '/Jamaat/HoobOutstandingvb.aspx',
                'postFields' => $fields,
            ];
        }

        $reports = [];
        foreach ($this->curlMany($requests) as $i => $resp) {
            if ($resp['status'] !== 200) {
                throw new \RuntimeException("HoobOutstandingvb.aspx search failed with HTTP {$resp['status']}.");
            }

            $reports[(string) $itsNos[$i]] = $this->parseHoobDueRows($resp['body']);
        }

        return $reports;
    }

    /**
     * @return array<int, array{hoobName: string, takhmeenYear: string, itsNo: string, fullName: string, sabeelNo: string, mobile: string, email: string, takhmeenAmount: float, due: float}>
     */
    private function parseHoobDueRows(string $html): array
    {
        if (!preg_match('/<tbody>(.*?)<\/tbody>/is', $html, $tbodyMatch)) {
            return [];
        }

        $rows = [];
        foreach ($this->extractTableRows($tbodyMatch[1]) as $cells) {
            // A real row always has an ITS No; the footer "Total:" row doesn't.
            if (count($cells) < 12 || trim($cells[4]) === '') {
                continue;
            }

            $rows[] = [
                'hoobName' => $cells[2],
                'takhmeenYear' => $cells[3],
                'itsNo' => $cells[4],
                'fullName' => $cells[5],
                'sabeelNo' => $cells[6],
                'mobile' => $cells[7],
                'email' => $cells[8],
                'takhmeenAmount' => (float) str_replace(',', '', $cells[9]),
                'due' => (float) str_replace(',', '', $cells[10]),
            ];
        }

        return $rows;
    }

    /**
     * Reads the academic-year dropdown on MadresaFeeOutstanding.aspx and returns
     * [id => label], e.g. [8 => '2026-2027'] — same scrape-live-each-run approach
     * as getFiscalYears(); pick the current one the same way (array_key_last()),
     * since options are rendered oldest-to-newest.
     *
     * @return array<int, string>
     */
    public function getMadresaAcademicYears(): array
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/Jamaat/MadresaFeeOutstanding.aspx');
        $options = HtmlForm::extractOptionsById($resp['body'], 'JamaatContent_MainContent_ddlacadmicyear');

        $years = [];
        foreach ($options as $value => $label) {
            // PHP casts purely-numeric array keys to int, and ctype_digit()
            // reinterprets a small int argument as an ASCII code rather than a
            // number to check — cast back to string first or e.g. 8 ("2026-2027")
            // is treated as chr(8) and silently dropped.
            if (ctype_digit((string) $value)) {
                $years[(int) $value] = $label;
            }
        }

        if ($years === []) {
            throw new \RuntimeException('Could not find any academic years in ddlacadmicyear on MadresaFeeOutstanding.aspx.');
        }

        return $years;
    }

    /**
     * Returns every enrolled Madresa student and their linked HOF, keyed by the
     * student's own ITS No — via MadresaStudentEnrollmentList.aspx, which loads
     * the whole jamaat's student roster by default with no search needed
     * (confirmed ~60 rows, not paginated). This is the only place a student's ITS
     * links to their family's HOF ITS — getMadresaFeeDueReport()'s rows only have
     * the student's own details, no Sabeel/HOF reference at all.
     *
     * @return array<string, array{studentName: string, standard: string, hofItsNo: string, hofName: string, contact: string}>
     */
    public function getMadresaStudentRoster(): array
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/Jamaat/MadresaStudentEnrollmentList.aspx');
        if ($resp['status'] !== 200) {
            throw new \RuntimeException("MadresaStudentEnrollmentList.aspx failed with HTTP {$resp['status']}.");
        }

        if (!preg_match('/<tbody>(.*?)<\/tbody>/is', $resp['body'], $tbodyMatch)) {
            return [];
        }

        $roster = [];
        foreach ($this->extractTableRows($tbodyMatch[1]) as $cells) {
            // A real row always has a Student ITS No.
            if (count($cells) < 7 || trim($cells[3]) === '') {
                continue;
            }

            $roster[$cells[3]] = [
                'studentName' => $cells[2],
                'standard' => $cells[1],
                'hofItsNo' => $cells[4],
                'hofName' => $cells[5],
                'contact' => $cells[6],
            ];
        }

        return $roster;
    }

    /**
     * Scrapes MadresaFeeOutstanding.aspx ("Fee Due Report") for one academic year
     * (a required filter — see getMadresaAcademicYears()). Leaving the Standard
     * (class) filter blank returns every student's dues for that year in one call.
     * Rows are keyed by the *student's* own ITS No, not any Sabeel/HOF — cross-
     * reference with getMadresaStudentRoster() to attribute a student's due to
     * their family.
     *
     * Requires the same elevated login as getSabeelDueReport().
     *
     * @return array<int, array{studentItsNo: string, studentName: string, standard: string, totalDue: float}>
     */
    public function getMadresaFeeDueReport(int $academicYearId): array
    {
        $this->assertLoggedIn();

        $resp = $this->curl('GET', $this->baseUrl . '/Jamaat/MadresaFeeOutstanding.aspx');
        $fields = HtmlForm::extractFields($resp['body']);
        $fields['ctl00$ctl00$JamaatContent$MainContent$ddlacadmicyear'] = (string) $academicYearId;
        $fields['ctl00$ctl00$JamaatContent$MainContent$ButtonSearch'] = 'Search';

        $searchResp = $this->curl('POST', $this->baseUrl . '/Jamaat/MadresaFeeOutstanding.aspx', $fields);
        if ($searchResp['status'] !== 200) {
            throw new \RuntimeException("MadresaFeeOutstanding.aspx search failed with HTTP {$searchResp['status']}.");
        }

        if (!preg_match('/<tbody>(.*?)<\/tbody>/is', $searchResp['body'], $tbodyMatch)) {
            return [];
        }

        $rows = [];
        foreach ($this->extractTableRows($tbodyMatch[1]) as $cells) {
            // A real row always has a Student ITS No.
            if (count($cells) < 13 || trim($cells[3]) === '') {
                continue;
            }

            $rows[] = [
                'studentItsNo' => $cells[3],
                'studentName' => $cells[2],
                'standard' => $cells[4],
                'totalDue' => (float) str_replace(',', '', $cells[12]),
            ];
        }

        return $rows;
    }

    /**
     * Parses a <tbody>...</tbody> fragment's <tr> rows into per-cell text arrays
     * (tags stripped, <br> collapsed to a space, entities decoded, trimmed) — the
     * common shape of every classic-GridView report page scraped in this class.
     *
     * @return array<int, array<int, string>>
     */
    private function extractTableRows(string $tbodyHtml): array
    {
        $rows = [];
        preg_match_all('/<tr>(.*?)<\/tr>/is', $tbodyHtml, $trMatches);
        foreach ($trMatches[1] as $trHtml) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/is', $trHtml, $tdMatches);
            $rows[] = array_map(
                // A blank-looking cell (e.g. the report's own "Total:" footer row)
                // is rendered as &nbsp;, which decodes to a non-breaking space —
                // trim() only strips ASCII whitespace, so that's normalized to a
                // regular space first or callers' "is this cell empty" checks would
                // never see it as empty.
                static fn (string $cell) => trim(str_replace(
                    "\xC2\xA0",
                    ' ',
                    html_entity_decode(strip_tags(str_replace(['<br />', '<br/>', '<br>'], ' ', $cell)), ENT_QUOTES)
                )),
                $tdMatches[1]
            );
        }

        return $rows;
    }

    /**
     * Generic authenticated GET, for pages without a dedicated method (e.g.
     * MumineenProfile.aspx, SabeelDashboard.aspx).
     *
     * @return array{status: int, body: string}
     */
    public function get(string $path): array
    {
        $this->assertLoggedIn();

        return $this->curl('GET', $this->baseUrl . $path);
    }

    /**
     * Generic authenticated classic (full-page) form POST.
     *
     * @param array<string, string> $fields
     * @return array{status: int, body: string}
     */
    public function postForm(string $path, array $fields): array
    {
        $this->assertLoggedIn();

        return $this->curl('POST', $this->baseUrl . $path, $fields);
    }

    private function assertLoggedIn(): void
    {
        if (!$this->loggedIn) {
            throw new \RuntimeException('Call login() before making SOAP calls.');
        }
    }

    private function extractHiddenField(string $html, string $id): ?string
    {
        if (preg_match('/id="' . preg_quote($id, '/') . '"\s+value="([^"]*)"/', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_XML1);
        }

        return null;
    }

    /**
     * Runs many independent authenticated requests in parallel, at most
     * $maxConcurrency at a time, with the same transient-failure retries as
     * curl(). Used to fan out the per-member report lookups instead of paying
     * one round-trip each in series.
     *
     * Response cookies are intentionally NOT written back to the cookie jar
     * here (see makeHandle()): concurrent handles sharing one jar would race
     * on it, and every request routed through this method is a read-only
     * query made with the session cookie login() already stored.
     *
     * @param array<int, array{method: string, url: string, postFields?: array<string, string>|null, extraHeaders?: string[], rawBody?: string|null}> $requests
     * @return array<int, array{status: int, body: string}> Same keys as $requests.
     */
    public function curlMany(array $requests, int $maxConcurrency = 6): array
    {
        if ($requests === []) {
            return [];
        }

        $multi = curl_multi_init();
        $results = [];
        $queue = array_keys($requests);
        $handles = [];  // request index => CurlHandle
        $attempts = []; // request index => attempts made

        $fill = function () use (&$queue, &$handles, &$attempts, $requests, $multi, $maxConcurrency): void {
            while ($queue !== [] && count($handles) < $maxConcurrency) {
                $i = array_shift($queue);
                $req = $requests[$i];
                $attempts[$i] = ($attempts[$i] ?? 0) + 1;
                $ch = $this->makeHandle(
                    $req['method'],
                    $req['url'],
                    $req['postFields'] ?? null,
                    $req['extraHeaders'] ?? [],
                    $req['rawBody'] ?? null,
                    false
                );
                curl_multi_add_handle($multi, $ch);
                $handles[$i] = $ch;
            }
        };

        $fill();
        do {
            do {
                $mrc = curl_multi_exec($multi, $running);
            } while ($mrc === CURLM_CALL_MULTI_PERFORM);

            while (($info = curl_multi_info_read($multi)) !== false) {
                $ch = $info['handle'];
                $i = array_search($ch, $handles, true);
                $errno = $info['result'];
                $body = curl_multi_getcontent($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = $errno !== CURLE_OK ? curl_error($ch) : '';
                curl_multi_remove_handle($multi, $ch);
                unset($handles[$i], $ch);

                $transient = $errno !== CURLE_OK || $status >= 500 || $status === 429;
                if ($transient && $attempts[$i] < self::HTTP_MAX_ATTEMPTS) {
                    $queue[] = $i;
                } elseif ($errno !== CURLE_OK) {
                    foreach ($handles as $pending) {
                        curl_multi_remove_handle($multi, $pending);
                    }
                    unset($multi);

                    throw new \RuntimeException("cURL request to {$requests[$i]['url']} failed after {$attempts[$i]} attempt(s): $error");
                } else {
                    $results[$i] = ['status' => $status, 'body' => $body];
                }
            }

            $fill();
            if ($running > 0 && curl_multi_select($multi, 1.0) === -1) {
                usleep(100_000);
            }
        } while ($running > 0 || $handles !== [] || $queue !== []);

        // curl_multi_close() is deprecated as of PHP 8.5, like curl_close().
        unset($multi);

        ksort($results);

        return $results;
    }

    /**
     * Builds one cURL handle for an authenticated request. Cookie writes are
     * opt-in: curlMany() runs several handles against the same jar at once,
     * so only the serial curl() path persists response cookies.
     *
     * @param array<string, string>|null $postFields
     * @param string[] $extraHeaders
     */
    private function makeHandle(
        string $method,
        string $url,
        ?array $postFields,
        array $extraHeaders,
        ?string $rawBody,
        bool $persistCookies
    ): \CurlHandle {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (jamaat-pledge-report)',
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::HTTP_CONNECT_TIMEOUT_SECONDS,
            CURLOPT_LOW_SPEED_LIMIT => self::HTTP_STALL_BYTES_PER_SECOND,
            CURLOPT_LOW_SPEED_TIME => self::HTTP_STALL_SECONDS,
            CURLOPT_HTTPHEADER => $extraHeaders,
        ]);
        if ($persistCookies) {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $this->cookieJar);
        }

        // Local XAMPP installs commonly ship without a CA bundle wired up.
        // If we've vendored one for local dev, use it; production LAMP hosts
        // normally have valid system CA certs already, so this is a no-op there.
        $localCaBundle = __DIR__ . '/../config/cacert.pem';
        if (is_file($localCaBundle)) {
            curl_setopt($ch, CURLOPT_CAINFO, $localCaBundle);
        }

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($rawBody !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
            } elseif ($postFields !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
            }
        }

        return $ch;
    }

    /**
     * @param array<string, string>|null $postFields
     * @param string[] $extraHeaders
     * @return array{status: int, body: string}
     */
    private function curl(string $method, string $url, ?array $postFields = null, array $extraHeaders = [], ?string $rawBody = null): array
    {
        for ($attempt = 1; ; $attempt++) {
            $ch = $this->makeHandle($method, $url, $postFields, $extraHeaders, $rawBody, true);
            $body = curl_exec($ch);
            $error = $body === false ? curl_error($ch) : '';
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            // curl_close() is deprecated as of PHP 8.5 (it has had no effect
            // since 8.0, where the handle became a self-freeing object) — just
            // drop the reference instead.
            unset($ch);

            // A completed response is only worth retrying if the server itself
            // failed transiently; 4xx (bad credentials, missing page) won't
            // improve on a second try.
            $transient = $body === false || $status >= 500 || $status === 429;
            if (!$transient || $attempt >= self::HTTP_MAX_ATTEMPTS) {
                if ($body === false) {
                    throw new \RuntimeException("cURL request to $url failed after $attempt attempt(s): $error");
                }

                return ['status' => $status, 'body' => $body];
            }

            // 1s, then 2s. The host's outages last minutes, but so does a
            // single hung request, so a couple of cheap retries usually ride
            // out the blip without stalling the whole run.
            usleep($attempt * 1_000_000);
        }
    }
}
