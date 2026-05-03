<?php
declare(strict_types=1);

/**
 * ============================================================================
 * [1. CONFIGURATION] 설정 영역
 * ============================================================================
 */
final class Config
{
    public const DB_HOST = 'localhost';
    public const DB_PORT = 3306;
    public const DB_NAME = 'espdata';
    public const DB_USER = 'root';
    public const DB_PASS = 'softclass';
    
    public const ITEMS_PER_PAGE = 50;
}

/**
 * ============================================================================
 * [2. DATABASE & LOGIC] 데이터베이스 처리 및 비즈니스 로직
 * ============================================================================
 */
class Database
{
    private PDO $pdo;

    public function __construct()
    {
        $dsn = sprintf("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4", 
            Config::DB_HOST, Config::DB_PORT, Config::DB_NAME
        );
        
        $this->pdo = new PDO($dsn, Config::DB_USER, Config::DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    /** Helper: SQL 인젝션 방지를 위한 테이블/컬럼명 검증 */
    private function validateName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new Exception("유효하지 않은 식별자입니다: {$name}");
        }
    }

    /** Helper: EUC-KR 바이트 데이터를 UTF-8 문자열로 변환 (단일 Row) */
    private function decodeEucKr(array &$row, array $binaryCols): void
    {
        foreach ($binaryCols as $col) {
            if (isset($row[$col]) && is_string($row[$col])) {
                $row[$col] = mb_convert_encoding($row[$col], 'UTF-8', 'EUC-KR');
            }
        }
    }

    /** Helper: 공통 Prefix 계산 로직 (최소 2개 ~ 최대 3개 필드 대조) */
    private function calculatePrefix(array $cols): string
    {
        $limit = min(3, count($cols));
        if ($limit < 2) return '';

        $commonStr = strtolower((string)$cols[0]);
        for ($i = 1; $i < $limit; $i++) {
            $curr = strtolower((string)$cols[$i]);
            $newCommon = '';
            for ($j = 0; $j < min(strlen($commonStr), strlen($curr)); $j++) {
                if ($commonStr[$j] === $curr[$j]) $newCommon .= $commonStr[$j];
                else break;
            }
            $commonStr = $newCommon;
            if ($commonStr === '') return '';
        }
        
        return rtrim(strtoupper(substr((string)$cols[0], 0, strlen($commonStr))), '_');
    }

    /**
     * 사이드바 출력용: 테이블 목록, 대략적인 row 갯수 및 Prefix 일괄 조회
     */
    public function getTables(): array
    {
        $tables = $this->pdo->query(
            "SELECT TABLE_NAME as name, TABLE_ROWS as rows 
             FROM information_schema.tables 
             WHERE TABLE_SCHEMA = '" . Config::DB_NAME . "' 
               AND TABLE_NAME NOT LIKE 'tmp%' AND TABLE_NAME NOT LIKE '%\_temp' 
             ORDER BY TABLE_NAME"
        )->fetchAll();

        $allCols = $this->pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME 
             FROM information_schema.columns 
             WHERE TABLE_SCHEMA = '" . Config::DB_NAME . "' 
             ORDER BY TABLE_NAME, ORDINAL_POSITION"
        )->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN);

        foreach ($tables as &$t) {
            $t['prefix'] = $this->calculatePrefix($allCols[$t['name']] ?? []);
        }

        return $tables;
    }

    /**
     * 테이블 스키마 조회: VARBINARY 컬럼, 인덱싱, Prefix 확인
     */
    private function getTableMetadata(string $table): array
    {
        $this->validateName($table);

        $columns = $this->pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();
        $indexes = $this->pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll();

        $pkColumn = current(array_filter($indexes, fn($idx) => $idx['Key_name'] === 'PRIMARY'))['Column_name'] ?? null;
        $indexedCols = array_values(array_unique(array_column($indexes, 'Column_name')));
        
        $binaryCols = array_column(array_filter($columns, fn($col) => 
            str_contains(strtolower($col['Type']), 'binary') || str_contains(strtolower($col['Type']), 'blob')
        ), 'Field');

        return [
            'columns' => array_column($columns, 'Field'),
            'indexed' => $indexedCols,
            'binary'  => $binaryCols,
            'pk'      => $pkColumn,
            'prefix'  => $this->calculatePrefix(array_column($columns, 'Field')) 
        ];
    }

    /**
     * 필터링용 고유(Distinct) 값 조회 API
     */
    public function getDistinctValues(string $table, string $colsStr): array
    {
        $this->validateName($table);
        $meta = $this->getTableMetadata($table);
        $res = [];
        
        foreach (array_filter(explode(',', $colsStr)) as $col) {
            $this->validateName($col);
            $values = $this->pdo->query("SELECT DISTINCT `{$col}` FROM `{$table}` WHERE `{$col}` IS NOT NULL ORDER BY `{$col}` ASC LIMIT 500")->fetchAll(PDO::FETCH_COLUMN);
            
            if (in_array($col, $meta['binary'], true)) {
                $values = array_map(fn($v) => is_string($v) ? mb_convert_encoding($v, 'UTF-8', 'EUC-KR') : $v, $values);
            }
            $res[$col] = $values;
        }
        return $res;
    }

    /**
     * 특정 테이블의 특정 Row 하나를 ID로 조회 (Modal 호출용 API)
     */
    public function getRowData(string $table, string $id): array
    {
        $this->validateName($table);
        $meta = $this->getTableMetadata($table);
        $pkCol = $meta['pk'] ?? $meta['columns'][0];

        $stmt = $this->pdo->prepare("SELECT * FROM `{$table}` WHERE `{$pkCol}` = :id LIMIT 1");
        $stmt->execute(['id' => $id]);
        
        if (!($row = $stmt->fetch())) throw new Exception("ID '{$id}' 에 대한 데이터를 찾을 수 없습니다.");

        $this->decodeEucKr($row, $meta['binary']);

        return ['meta' => $meta, 'row' => $row];
    }

    /**
     * 메인 화면 출력용: 페이징, 정렬, 필터, 검색 적용된 데이터 조회
     */
    public function getTableData(string $table, int $page, string $sortCol, string $sortDir, string $date = '', string $searchCol = '', string $searchKeyword = '', array $filters = []): array
    {
        $this->validateName($table);
        $meta = $this->getTableMetadata($table);

        $conds = []; $params = [];

        // 1. 날짜 필터
        if ($date !== '' && $meta['pk']) {
            $conds[] = "`{$meta['pk']}` >= :dateParam";
            $params['dateParam'] = str_replace('-', '', $date);
        }

        // 2. 부분 일치 검색
        if ($searchCol !== '' && $searchKeyword !== '' && in_array($searchCol, $meta['indexed'], true)) {
            $conds[] = "`{$searchCol}` LIKE :searchKeyword";
            $params['searchKeyword'] = in_array($searchCol, $meta['binary'], true) 
                ? "%" . mb_convert_encoding($searchKeyword, 'EUC-KR', 'UTF-8') . "%" 
                : "%{$searchKeyword}%";
        }

        // 3. 컬럼 필터 (옵션 선택)
        foreach ($filters as $fCol => $fVal) {
            if ($fVal !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $fCol)) {
                $conds[] = "`{$fCol}` = :f_{$fCol}";
                $params["f_{$fCol}"] = in_array($fCol, $meta['binary'], true) 
                    ? mb_convert_encoding($fVal, 'EUC-KR', 'UTF-8') 
                    : $fVal;
            }
        }

        $whereSql = empty($conds) ? "" : "WHERE " . implode(" AND ", $conds);

        // 4. 정렬 로직
        if ($sortCol === '' && $meta['pk']) {
            $sortCol = $meta['pk'];
            $sortDir = ($date !== '') ? 'ASC' : 'DESC';
        }
        $orderSql = ($sortCol !== '' && in_array($sortCol, $meta['indexed'], true)) 
            ? "ORDER BY `{$sortCol}` " . (strtoupper($sortDir) === 'DESC' ? 'DESC' : 'ASC') 
            : "";

        $limit = Config::ITEMS_PER_PAGE;
        $offset = ($page - 1) * $limit;

        // 데이터 조회
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$table}` {$whereSql}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
        
        $stmt = $this->pdo->prepare("SELECT * FROM `{$table}` {$whereSql} {$orderSql} LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        $data = $stmt->fetchAll();

        // 인코딩 변환
        if (!empty($meta['binary'])) {
            foreach ($data as &$row) $this->decodeEucKr($row, $meta['binary']);
        }

        return [
            'meta'  => $meta,
            'data'  => $data,
            'total' => $total,
            'page'  => $page,
            'pages' => max(1, (int) ceil($total / $limit))
        ];
    }
}

/**
 * ============================================================================
 * [3. API ROUTER] 프론트엔드의 Fetch 요청을 처리하는 영역
 * ============================================================================
 */
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $db = new Database();
        
        $response = match ($_GET['api']) {
            'tables'   => $db->getTables(),
            'data'     => $db->getTableData(
                $_GET['table'] ?? '', max(1, (int)($_GET['page'] ?? 1)),
                $_GET['sort'] ?? '', $_GET['dir'] ?? '', $_GET['date'] ?? '',
                $_GET['searchCol'] ?? '', $_GET['searchKeyword'] ?? '',
                $_GET['filters'] ?? [] 
            ),
            'distinct' => $db->getDistinctValues($_GET['table'] ?? '', $_GET['cols'] ?? ''),
            'row'      => $db->getRowData($_GET['table'] ?? '', $_GET['id'] ?? ''),
            default    => throw new Exception("알 수 없는 API 요청입니다.")
        };

        echo json_encode(['success' => true, 'data' => $response], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}
?>
<!-- 
 * ============================================================================
 * [4. VIEW / HTML] 화면 구조 및 동적 스크립트 영역 (Vanilla JS + TailwindCSS)
 * ============================================================================
-->
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>e-Sangin PRO Database Viewer</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #f1f1f1; }
        ::-webkit-scrollbar-thumb { background: #c1c1c1; border-radius: 4px; }
        ::-webkit-scrollbar-thumb:hover { background: #a8a8a8; }
    </style>
</head>
<body class="bg-gray-100 flex h-screen text-gray-800 font-sans overflow-hidden">

    <!-- Left Sidebar -->
    <aside class="w-80 bg-white border-r border-gray-200 flex flex-col h-full shadow-sm">
        <div class="p-5 border-b border-gray-200 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-database text-blue-600 text-xl"></i>
                <h1 class="font-bold text-lg text-gray-800 tracking-tight">e상인 Data Viewer</h1>
            </div>
            <button onclick="toggleEmptyTables()" id="toggleEmptyBtn" class="text-gray-400 hover:text-blue-600 transition" title="빈 테이블 숨기기">
                <i class="fa-regular fa-eye"></i>
            </button>
        </div>
        <div class="flex-1 overflow-y-auto p-3">
            <div id="loadingTables" class="text-center text-sm text-gray-500 py-5">테이블 로딩 중...</div>
            <ul id="tableList" class="space-y-1"></ul>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="flex-1 flex flex-col h-full bg-gray-50 overflow-hidden relative">
        <header class="bg-white px-6 py-4 border-b border-gray-200 flex justify-between items-center shadow-sm z-10 flex-wrap gap-y-3">
            <h2 id="currentTableName" class="text-xl font-semibold text-gray-700 uppercase flex items-center whitespace-nowrap">
                테이블을 선택해주세요
            </h2>
            <div class="flex flex-wrap items-center gap-3">
                <div id="dateFilterContainer" class="hidden flex items-center gap-2 bg-gray-50 px-3 py-1 rounded border border-gray-200">
                    <label for="dateFilter" class="text-sm font-medium text-gray-600"><i class="fa-regular fa-calendar mr-1"></i> 기준일:</label>
                    <input type="date" id="dateFilter" onchange="changeDate(this.value)" class="bg-transparent border-none outline-none text-sm focus:ring-0 text-gray-700 cursor-pointer">
                    <button onclick="changeDate('')" class="text-gray-400 hover:text-red-500 transition ml-1" title="초기화"><i class="fa-solid fa-xmark"></i></button>
                </div>
                
                <div id="searchContainer" class="hidden flex items-center gap-2 bg-gray-50 px-3 py-1 rounded border border-gray-200">
                    <i class="fa-solid fa-search text-gray-400 text-xs"></i>
                    <select id="searchCol" class="bg-transparent border-none outline-none text-sm font-bold text-gray-600 focus:ring-0 cursor-pointer p-0 m-0 w-auto"></select>
                    <input type="text" id="searchKeyword" placeholder="부분 일치 검색" class="bg-white border border-gray-300 rounded px-2 py-0.5 text-sm focus:outline-none focus:border-blue-500 w-36" onkeydown="if(event.key==='Enter') executeSearch()">
                    <button onclick="executeSearch()" class="bg-indigo-600 hover:bg-indigo-700 text-white px-2 py-0.5 rounded transition shadow-sm text-xs ml-1">검색</button>
                    <button onclick="clearSearch()" class="text-gray-400 hover:text-red-500 transition ml-1" title="초기화"><i class="fa-solid fa-xmark"></i></button>
                </div>

                <div id="paginationTop" class="hidden flex gap-2 items-center text-sm ml-2">
                    <span id="pageInfo" class="mr-3 font-medium text-gray-600"></span>
                    <button onclick="changePage(-1)" class="bg-white border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded transition shadow-sm">이전</button>
                    <button onclick="changePage(1)" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1.5 rounded transition shadow-sm">다음</button>
                </div>
            </div>
        </header>

        <div class="flex-1 flex flex-col min-h-0 p-6" id="tableContainerWrapper">
            <div id="loadingData" class="hidden text-center py-20">
                <i class="fa-solid fa-circle-notch fa-spin text-4xl text-blue-500"></i>
                <p class="mt-3 text-gray-500 font-medium">데이터를 불러오는 중입니다...</p>
            </div>
            
            <div id="emptyState" class="text-center py-20 text-gray-400">
                <i class="fa-solid fa-table text-5xl mb-3"></i>
                <p>좌측에서 조회할 테이블을 선택하세요.</p>
            </div>

            <div class="bg-white rounded-lg shadow-sm border border-gray-200 hidden flex-1 min-h-0 overflow-auto relative" id="dataTableContainer">
                <table class="min-w-full divide-y divide-gray-200 table-auto" id="dataTable">
                    <thead class="bg-gray-50 sticky top-0 z-10 shadow-[0_1px_2px_rgba(0,0,0,0.1)]">
                        <tr id="tableHead"></tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200" id="tableBody"></tbody>
                </table>
            </div>
        </div>
    </main>

    <!-- Modal -->
    <div id="infoModal" class="hidden fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-lg shadow-xl w-[44rem] max-w-full max-h-[90vh] flex flex-col transform transition-all relative">
            <div id="modalLoading" class="hidden absolute inset-0 bg-white/80 z-20 flex items-center justify-center rounded-lg">
                <i class="fa-solid fa-circle-notch fa-spin text-3xl text-indigo-500"></i>
            </div>
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center bg-gray-50 rounded-t-lg">
                <h3 id="infoModalTitle" class="text-lg font-bold text-gray-800 flex items-center">
                    <i class="fa-solid fa-table-list text-indigo-500 mr-2"></i><span id="infoModalTableName" class="uppercase"></span>
                </h3>
                <button onclick="closeModal()" class="text-gray-400 hover:text-red-500 transition"><i class="fa-solid fa-xmark text-xl"></i></button>
            </div>
            <div class="p-6 overflow-y-auto flex-1 bg-white">
                <table class="min-w-full divide-y divide-gray-200 border border-gray-200 rounded-md overflow-hidden">
                    <tbody id="infoModalContent" class="divide-y divide-gray-200"></tbody>
                </table>
            </div>
            <div class="px-6 py-4 border-t border-gray-200 bg-gray-50 rounded-b-lg">
                <button onclick="closeModal()" class="w-full bg-indigo-600 text-white rounded py-2.5 font-medium hover:bg-indigo-700 transition shadow-sm">닫기</button>
            </div>
        </div>
    </div>

    <script>
        // ==========================================
        // 1. MAPPINGS & UTILS (추상화 및 모듈화)
        // ==========================================
        const fmMappings = {
            global: {
                "*utsendcode": "usertran", "*swcode": "sawon", "*utcode": "usertran",
                "*cicode": "carditem", "*jpcode": "jeapum", "*mccode": "makercode",
                "*jpmccode": "makercode", "*pbccode": "passbookstate", "*cipbccode": "passbookstate",
                "*utswcode": "usertransawon", "*uid2": "useridinfo", "~uid": "useridinfo",
                "*uidcode": "useridinfo", "*jpuid": "useridinfo", "*jpuid2": "useridinfo", "*uid": "useridinfo", 
            },
            local: {
                "saleticketlist": { "stlticketcode": "saleticket" },
                "etcmoney": { "etcstatecode": "etcstate" },
                "estimatelist": { "emlticketcode": "estimate" },
                "passbook": { "pbccode": "passbookstate" }
            },
            seperated: { 
                "emlticketcode": true, "stlticketcode": true, "utmuid": true, "utmuid2": true,
                "utsutcode": true, "uttutcode": true, "uttutswcode": true, "wijgtkcode": true,
            },
            filter: { 
                "*state" : true, "*killed" : true, "*okstate" : true
            }
        };

        const Utils = {
            isValidId: (val) => val && (/^\d{23}$/.test(String(val).trim()) || /^0{2,4}$/.test(String(val).trim())),
            formatName: (col, prefix) => {
                if (!prefix) return col;
                const lCol = col.toLowerCase(), lPref = prefix.toLowerCase();
                if (lCol.startsWith(lPref + '_')) return '~' + col.substring(prefix.length + 1);
                if (lCol.startsWith(lPref)) return '*' + col.substring(prefix.length);
                return col;
            },
            getMappedTable: (table, col, prefix) => {
                const lTable = table.toLowerCase(), lCol = col.toLowerCase();
                const fCol = Utils.formatName(col, prefix).toLowerCase();
                return fmMappings.local[lTable]?.[lCol] || fmMappings.global[fCol] || null;
            },
            isFilterable: (col, prefix) => fmMappings.filter[Utils.formatName(col, prefix).toLowerCase()] || false,
            escapeHtml: (str) => String(str).replace(/</g, '&lt;').replace(/>/g, '&gt;'),
            escapeAttr: (str) => String(str).replace(/"/g, '&quot;').replace(/'/g, "\\'"),
            shouldMerge: (col, i, meta) => {
                const isPk = (meta.pk && col === meta.pk) || (!meta.pk && i === 0);
                const targetTable = Utils.getMappedTable(state.table, col, meta.prefix);
                const isSeparated = fmMappings.seperated[col.toLowerCase()];
                return !isPk && targetTable && !isSeparated && i + 1 < meta.columns.length;
            }
        };

        // ==========================================
        // 2. STATE & DOM CACHING
        // ==========================================
        const state = {
            tableList: [], hideEmptyTables: false, table: null, page: 1, sortCol: '', sortDir: '', 
            date: '', searchCol: '', searchKeyword: '', filters: {}, distinctValues: {}, 
            totalPages: 1, isLoading: false, currentData: [], currentMeta: null 
        };

        const el = {
            tableList: document.getElementById('tableList'), loadingTables: document.getElementById('loadingTables'),
            tableName: document.getElementById('currentTableName'), dateFilterContainer: document.getElementById('dateFilterContainer'),
            dateFilter: document.getElementById('dateFilter'), searchContainer: document.getElementById('searchContainer'),
            searchCol: document.getElementById('searchCol'), searchKeyword: document.getElementById('searchKeyword'),
            paginationTop: document.getElementById('paginationTop'), pageInfo: document.getElementById('pageInfo'),
            loadingData: document.getElementById('loadingData'), emptyState: document.getElementById('emptyState'),
            dataTableContainer: document.getElementById('dataTableContainer'), tableHead: document.getElementById('tableHead'),
            tableBody: document.getElementById('tableBody'), modalLoading: document.getElementById('modalLoading')
        };

        // ==========================================
        // 3. UI GENERATORS (HTML 생성 추상화)
        // ==========================================
        const UI = {
            createSortBtn: (col, label, isSortable) => {
                if (!isSortable) return `<span title="${col} 정렬 불가" class="flex items-center gap-0.5 cursor-not-allowed opacity-30 text-gray-400"><i class="fa-solid fa-sort"></i> ${label}</span>`;
                
                const isSorted = state.sortCol === col || (state.sortCol === '' && col === state.currentMeta?.pk);
                const currentDir = isSorted && state.sortCol === col ? state.sortDir : (state.date !== '' ? 'ASC' : 'DESC');
                const sortIcon = isSorted ? (currentDir === 'ASC' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort';
                const textClass = isSorted ? 'text-blue-600 font-bold' : 'text-gray-400 hover:text-gray-600';
                
                return `<button onclick="toggleSort('${col}')" title="${col} 정렬" class="flex items-center gap-0.5 transition-colors focus:outline-none ${textClass}"><i class="fa-solid ${sortIcon}"></i> ${label}</button>`;
            },
            createHeaderSelect: (col, displayColName) => {
                const options = (state.distinctValues[col] || []).map(v => 
                    `<option value="${Utils.escapeAttr(v)}" ${state.filters[col] === String(v) ? 'selected' : ''}>${Utils.escapeHtml(v)}</option>`
                ).join('');
                return `
                    <select onclick="event.stopPropagation()" onchange="applyFilter('${col}', this.value)" class="bg-transparent border-none outline-none font-bold text-gray-600 focus:ring-0 cursor-pointer p-0 m-0 uppercase text-xs w-auto">
                        <option value="">${displayColName}</option>${options}
                    </select>`;
            },
            createCellContent: (val, codeVal, targetTable, isPk, rowIndex) => {
                if (isPk) {
                    const displayVal = val === null ? '<span class="text-gray-300 italic">null</span>' : Utils.escapeHtml(val);
                    return `<button onclick="showRowDetail(${rowIndex})" class="text-indigo-600 hover:text-indigo-800 font-bold underline decoration-indigo-300 underline-offset-4 transition-colors focus:outline-none">${displayVal}</button>`;
                }
                if (targetTable && Utils.isValidId(codeVal)) {
                    const linkText = (val !== null && val !== '') ? String(val) : String(codeVal);
                    return `<button onclick="openModalApi('${targetTable}', '${Utils.escapeAttr(codeVal)}')" class="text-emerald-600 hover:text-emerald-800 font-semibold underline decoration-emerald-300 underline-offset-4 transition-colors focus:outline-none flex items-center gap-1.5"><i class="fa-solid fa-link text-[10px] opacity-60"></i><span class="max-w-[280px] truncate" title="참조: ${targetTable.toUpperCase()} [${codeVal}]">${Utils.escapeHtml(linkText)}</span></button>`;
                }
                const text = (val !== null && val !== '') ? String(val) : (codeVal !== null && codeVal !== '' ? String(codeVal) : '');
                if (text === '') return '<span class="text-gray-300 italic">null</span>';
                return `<div class="max-w-[300px] truncate" title="${Utils.escapeAttr(text)}">${Utils.escapeHtml(text)}</div>`;
            }
        };

        // ==========================================
        // 4. CORE LOGIC (데이터 패칭 및 렌더링)
        // ==========================================
        async function fetchTables() {
            try {
                const res = await fetch('?api=tables');
                const json = await res.json();
                if (!json.success) throw new Error(json.error);
                state.tableList = json.data; 
                el.loadingTables.classList.add('hidden');
                renderTableList(); 
            } catch (err) { el.loadingTables.textContent = "테이블 로드 실패"; console.error(err); }
        }

        function renderTableList() {
            el.tableList.innerHTML = state.tableList.map((t, index) => {
                if (state.hideEmptyTables && parseInt(t.rows || 0) === 0) return '';
                const prefixHtml = t.prefix ? `<span class="text-indigo-500 font-bold text-[11px] mr-1.5 shrink-0">${t.prefix}</span>` : '';
                return `
                    <li>
                        <button onclick="selectTable('${t.name}')" class="w-full text-left px-3 py-2 rounded-md hover:bg-blue-50 focus:bg-blue-100 transition flex justify-between items-center group ${state.table === t.name ? 'bg-blue-50 text-blue-700 font-medium' : 'text-gray-600'}">
                            <div class="flex items-center min-w-0 flex-1">
                                <span class="text-gray-400 text-[11px] mr-1.5 font-normal w-5 text-right shrink-0">${index + 1}.</span>
                                ${prefixHtml}<span class="truncate text-sm" title="${t.name.toUpperCase()}">${t.name.toUpperCase()}</span>
                            </div>
                            <span class="bg-gray-100 text-gray-500 text-[11px] px-2 py-0.5 rounded-full group-hover:bg-blue-200 group-hover:text-blue-800 transition shrink-0 ml-2">${new Intl.NumberFormat().format(t.rows || 0)}</span>
                        </button>
                    </li>`;
            }).join('');
        }

        function toggleEmptyTables() {
            state.hideEmptyTables = !state.hideEmptyTables;
            const btn = document.getElementById('toggleEmptyBtn');
            btn.innerHTML = `<i class="fa-regular fa-eye${state.hideEmptyTables ? '-slash' : ''}"></i>`;
            btn.className = `text-${state.hideEmptyTables ? 'blue-600' : 'gray-400'} hover:text-blue-600 transition`;
            btn.title = state.hideEmptyTables ? "모든 테이블 보기" : "빈 테이블 숨기기";
            renderTableList();
        }

        function selectTable(tableName) {
            Object.assign(state, { table: tableName, page: 1, sortCol: '', sortDir: '', date: '', searchCol: '', searchKeyword: '', filters: {}, distinctValues: {} });
            el.dateFilter.value = ''; el.searchKeyword.value = '';
            el.searchContainer.classList.add('hidden');
            el.tableName.innerHTML = `<i class="fa-solid fa-table-list mr-2 text-gray-400"></i> ${tableName}`;
            el.dateFilterContainer.classList.remove('hidden');
            renderTableList(); 
            loadData();
        }

        // 제어 이벤트 헬퍼
        function changeDate(val) { state.date = val; state.page = 1; loadData(); }
        function changePage(delta) { state.page = Math.max(1, Math.min(state.totalPages, state.page + delta)); loadData(); }
        function toggleSort(col) { state.sortDir = (state.sortCol === col && state.sortDir === 'ASC') ? 'DESC' : 'ASC'; state.sortCol = col; state.page = 1; loadData(); }
        function applyFilter(col, val) { state.filters[col] = val; state.page = 1; loadData(); }
        function executeSearch() { state.searchCol = el.searchCol.value; state.searchKeyword = el.searchKeyword.value.trim(); state.page = 1; loadData(); }
        function clearSearch() { el.searchKeyword.value = ''; state.searchCol = el.searchCol.options[0]?.value || ''; state.searchKeyword = ''; state.page = 1; loadData(); }

        function renderSearchDropdown(meta) {
            if (el.searchCol.dataset.table !== state.table) {
                const filterableCols = meta.indexed.filter(col => !Utils.isFilterable(col, meta.prefix));
                el.searchCol.innerHTML = filterableCols.map(col => `<option value="${col}">${Utils.formatName(col, meta.prefix)}</option>`).join('');
                el.searchCol.dataset.table = state.table;
                el.searchCol.value = (meta.pk && filterableCols.includes(meta.pk)) ? meta.pk : (filterableCols[0] || '');
            }
            if (state.searchCol) el.searchCol.value = state.searchCol;
            el.searchContainer.classList.remove('hidden');
        }

        async function loadData() {
            if (!state.table) return;
            el.emptyState.classList.add('hidden'); el.dataTableContainer.classList.add('hidden'); el.paginationTop.classList.add('hidden');
            el.loadingData.classList.remove('hidden');

            try {
                let url = `?api=data&table=${state.table}&page=${state.page}&sort=${state.sortCol}&dir=${state.sortDir}&date=${state.date}`;
                if (state.searchCol && state.searchKeyword) url += `&searchCol=${encodeURIComponent(state.searchCol)}&searchKeyword=${encodeURIComponent(state.searchKeyword)}`;
                for (const [k, v] of Object.entries(state.filters)) if (v !== '') url += `&filters[${encodeURIComponent(k)}]=${encodeURIComponent(v)}`;

                const res = await fetch(url);
                const json = await res.json();
                if (!json.success) throw new Error(json.error);

                Object.assign(state, { totalPages: json.data.pages, currentData: json.data.data, currentMeta: json.data.meta });
                const meta = state.currentMeta;

                renderSearchDropdown(meta);

                const filterColsToFetch = meta.columns.filter(col => Utils.isFilterable(col, meta.prefix));
                if (filterColsToFetch.length > 0 && Object.keys(state.distinctValues).length === 0) {
                    try {
                        const dRes = await fetch(`?api=distinct&table=${state.table}&cols=${filterColsToFetch.join(',')}`);
                        const dJson = await dRes.json();
                        if (dJson.success) state.distinctValues = dJson.data;
                    } catch (e) { console.error("고유 필터값 조회 실패:", e); }
                }

                el.tableName.innerHTML = `<i class="fa-solid fa-table-list mr-2 text-gray-400"></i> ${state.table}` + (meta.prefix ? ` <span class="text-indigo-500 font-bold ml-3">- ${meta.prefix}</span>` : '');
                
                renderTableHeaders(meta);
                renderTableBody(state.currentData, meta);

                el.pageInfo.textContent = `Page ${json.data.page} of ${json.data.pages} (총 ${new Intl.NumberFormat().format(json.data.total)}행)`;
                el.paginationTop.classList.remove('hidden'); el.dataTableContainer.classList.remove('hidden');
            } catch (err) {
                alert("데이터 로드 실패: " + err.message);
            } finally { el.loadingData.classList.add('hidden'); }
        }

        // ==========================================
        // 5. RENDERERS (테이블 헤더/바디)
        // ==========================================
        function renderTableHeaders(meta) {
            let html = '';
            for (let i = 0; i < meta.columns.length; i++) {
                const col = meta.columns[i];
                const displayColName = Utils.formatName(col, meta.prefix);
                const isFilterable = Utils.isFilterable(col, meta.prefix);
                const headerTextHtml = isFilterable && state.distinctValues[col] ? UI.createHeaderSelect(col, displayColName) : displayColName;

                if (Utils.shouldMerge(col, i, meta)) {
                    const nextCol = meta.columns[i+1];
                    const nextIsFilterable = Utils.isFilterable(nextCol, meta.prefix);
                    const codeSortHtml = UI.createSortBtn(col, 'C', meta.indexed.includes(col) && !isFilterable);
                    const nameSortHtml = UI.createSortBtn(nextCol, 'N', meta.indexed.includes(nextCol) && !nextIsFilterable);
                    
                    html += `<th scope="col" class="bg-gray-50 px-4 py-3 text-left text-xs font-bold text-gray-500 tracking-wider whitespace-nowrap">
                                <div class="flex items-center">${Utils.formatName(nextCol, meta.prefix)}<div class="ml-3 flex items-center gap-2 text-[10px] font-normal">${codeSortHtml}${nameSortHtml}</div></div>
                            </th>`;
                    i++; 
                } else {
                    const isSortable = meta.indexed.includes(col) && !isFilterable;
                    const sortBtnHtml = isSortable ? UI.createSortBtn(col, '', true).replace('</button>', '') : ''; // 꼼수: 일반 헤더는 버튼 텍스트 없이 아이콘만 표시되도록 재활용
                    
                    html += `<th scope="col" class="bg-gray-50 px-4 py-3 text-left text-xs font-bold ${isSortable ? 'text-gray-600 cursor-pointer hover:bg-gray-200 transition' : 'text-gray-500'} tracking-wider whitespace-nowrap" ${isSortable ? `onclick="toggleSort('${col}')"` : ''}>
                                <div class="flex items-center gap-1">${headerTextHtml} ${isSortable ? `<i class="fa-solid ${(state.sortCol === col || (state.sortCol === '' && col === meta.pk)) ? (state.sortDir === 'ASC' ? 'fa-sort-up text-blue-600' : 'fa-sort-down text-blue-600') : 'fa-sort text-gray-300'} ml-1 pointer-events-none"></i>` : ''}</div>
                            </th>`;
                }
            }
            el.tableHead.innerHTML = html;
        }

        function renderTableBody(data, meta) {
            if (data.length === 0) return el.tableBody.innerHTML = `<tr><td colspan="${meta.columns.length}" class="px-6 py-10 text-center text-gray-500">데이터가 없습니다.</td></tr>`;

            el.tableBody.innerHTML = data.map((row, rowIndex) => {
                let rowHtml = `<tr class="hover:bg-blue-50/50 transition">`;
                for (let i = 0; i < meta.columns.length; i++) {
                    const col = meta.columns[i];
                    const targetTable = Utils.getMappedTable(state.table, col, meta.prefix);
                    const isPk = (meta.pk && col === meta.pk) || (!meta.pk && i === 0);

                    if (Utils.shouldMerge(col, i, meta)) {
                        rowHtml += `<td class="px-4 py-2.5 text-sm text-gray-700 whitespace-nowrap">${UI.createCellContent(row[meta.columns[i+1]], row[col], targetTable, false, rowIndex)}</td>`;
                        i++; 
                    } else {
                        rowHtml += `<td class="px-4 py-2.5 text-sm text-gray-700 whitespace-nowrap">${UI.createCellContent(row[col], null, targetTable, isPk, rowIndex)}</td>`;
                    }
                }
                return rowHtml + `</tr>`;
            }).join('');
        }

        // ==========================================
        // 6. MODAL SYSTEM
        // ==========================================
        function showRowDetail(rowIndex) { renderAndShowModal(state.table, state.currentData[rowIndex], state.currentMeta); }

        async function openModalApi(targetTable, idValue) {
            el.modalLoading.classList.remove('hidden'); document.getElementById('infoModal').classList.remove('hidden');
            try {
                const res = await fetch(`?api=row&table=${encodeURIComponent(targetTable)}&id=${encodeURIComponent(idValue)}`);
                const json = await res.json();
                if (!json.success) throw new Error(json.error);
                renderAndShowModal(targetTable, json.data.row, json.data.meta);
            } catch (err) {
                alert("참조 데이터를 가져오지 못했습니다:\n" + err.message);
                if (document.getElementById('infoModalContent').innerHTML === '') closeModal();
            } finally { el.modalLoading.classList.add('hidden'); }
        }

        function renderAndShowModal(tableName, rowData, meta) {
            document.getElementById('infoModalTableName').innerHTML = tableName + (meta.prefix ? ` <span class="text-indigo-500 font-bold ml-2">- ${meta.prefix}</span>` : '');
            
            document.getElementById('infoModalContent').innerHTML = meta.columns.map((col, i) => {
                const isPk = (meta.pk && col === meta.pk) || (!meta.pk && i === 0);
                const targetTable = Utils.getMappedTable(tableName, col, meta.prefix);
                const valHtml = UI.createCellContent(rowData[col], rowData[col], targetTable, false, null); // 모달 안에서는 자기자신 PK 팝업 방지(false 처리)
                
                return `
                    <tr class="hover:bg-blue-50/30 transition-colors">
                        <td class="px-4 py-3 bg-gray-50 text-xs font-bold text-gray-600 w-1/3 border-r border-gray-200 break-all">${Utils.formatName(col, meta.prefix)}</td>
                        <td class="px-4 py-3 text-sm text-gray-800 break-all whitespace-pre-wrap">${valHtml}</td>
                    </tr>`;
            }).join('');
            
            document.getElementById('infoModal').classList.remove('hidden');
        }

        function closeModal() {
            document.getElementById('infoModal').classList.add('hidden');
            setTimeout(() => document.getElementById('infoModalContent').innerHTML = '', 300);
        }

        document.addEventListener('DOMContentLoaded', fetchTables);

    </script>
</body>
</html>
