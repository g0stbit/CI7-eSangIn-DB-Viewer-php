# e상인 MySQL Database Viewer (PHP)

단 하나의 PHP 파일(약 700줄)로 구성된 초경량 데이터베이스 뷰어입니다.
'e상인 Professional C/S 버전'의 MySQL 데이터베이스 구조를 직관적으로 파악하고, 복잡한 연관 데이터를 쉽게 탐색(Drill-down)할 수 있도록 설계되었습니다.

![Screenshot!](screenshot.jpg)
## 🚀 주요 특징

* **단일 파일 & 초경량:** 복잡한 프레임워크나 설정 없이 `index.php` 단 하나의 파일만 서버에 올리면 즉시 작동합니다.
* **스마트 Prefix 인식:** e상인 DB 특유의 컬럼 네이밍 규칙(Prefix)을 자동 분석하여, 컬럼명을 보기 쉽게 축약(`*`, `~`) 표시합니다.
* **연관 데이터 탐색 (Drill-down):** 물리적인 Foreign Key 제약 조건이 없는 e상인 DB 환경에서도, 자체 매핑(Mapping) 규칙을 통해 특정 Code나 ID를 클릭하면 대상 테이블의 정보를 모달(Modal) 팝업으로 즉시 연결하여 볼 수 있습니다.
* **필드 병합:** 의미가 연결된 Code 필드와 Name 필드(예: 담당자 코드, 담당자명)를 시각적으로 하나로 병합하여 출력합니다.
* **인코딩 자동 변환:** EUC-KR 기반의 `VARBINARY` 타입으로 저장된 e상인 데이터를 브라우저 환경에 맞게 UTF-8로 자동 디코딩하여 보여주고, 검색 시에도 역변환을 지원합니다.
* **강력한 데이터 필터링 & 검색:** 인덱스가 걸린 컬럼 대상 부분 일치 검색, 특정 상태(State) 컬럼의 고유값(Distinct) 자동 추출 및 드롭다운 필터, PK 기반의 기준일(날짜) 이후 데이터 조회 기능을 제공합니다.
* **모던 UI/UX:** Tailwind CSS를 적용한 깔끔하고 반응성 높은 인터페이스를 제공하며, 빈 테이블 숨기기 등의 편의 기능을 포함합니다.
* **최신 PHP 문법 활용:** PHP 8.x의 최신 문법(Match 표현식, 타입 힌팅 등)을 적용하여 코드를 간결하게 추상화했습니다.

## 🛠 사용 환경 (테스트 환경)

* **e상인:** Professional C/S 버젼 Ver 28.05 Build 105
* **OS:** Ubuntu Server 26.04 LTS
* **Web Server:** Nginx 1.28.3
* **PHP:** PHP-FPM 8.5
* **DB:** MySQL 5.7.29

## ⚙️ 설치 및 설정

1. 저장소의 `index.php` 파일을 웹 서버의 접근 가능한 디렉토리에 복사합니다.
2. `index.php` 파일 상단의 `[1. CONFIGURATION]` 영역을 실제 DB 환경에 맞게 수정합니다.

```php
final class Config
{
    public const DB_HOST = 'localhost'; // DB 서버 IP
    public const DB_PORT = 3306;
    public const DB_NAME = 'espdata';       // e상인 DB명
    public const DB_USER = 'root';       // DB 사용자명
    public const DB_PASS = 'softclass';      // DB 비밀번호
    
    public const ITEMS_PER_PAGE = 50;       // 페이지당 표시할 항목 수
}
```

## 🔗 연관 매핑 (`fmMappings`) 설정 안내

HTML/JS 영역에 정의된 `fmMappings` 객체를 수정하여, 어떤 필드를 클릭했을 때 어떤 테이블의 모달을 띄울지, 어떤 필드를 병합/필터링할지 커스터마이징 할 수 있습니다.

```javascript
const fmMappings = {
    global: {
        // 전역적으로 적용되는 매핑 규칙 
        // (예: `*utcode`가 포함된 필드는 무조건 `usertran` 테이블 참조)
        "*utcode": "usertran",
        "~id": "useridinfo"
    },
    local: {
        // 특정 테이블 내에서만 적용되는 매핑 규칙 
        // (예: `saleticketlist` 테이블의 `stlticketcode` 필드는 `saleticket` 테이블 참조)
        "saleticketlist": { "stlticketcode": "saleticket" }
    },
    seperated: { 
        // 필드 병합(Code+Name) 규칙에서 제외할 필드 목록
        "emlticketcode": true,
        "stlticketcode": true
    },
    filter: { 
        // 테이블 상단에 고유값 드롭다운 필터를 생성할 컬럼 목록
        "*state" : true,
        "*killed" : true
    }
};
```

## 📄 라이선스

이 프로젝트는 MIT 라이선스(MIT License)에 따라 배포됩니다. 자유롭게 사용 및 수정이 가능합니다.
