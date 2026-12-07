# Dictionary editorial qua MCP — hướng dẫn vận hành

Quy trình chính thức cho ChatGPT khi biên tập từ điển đồng hồ. ChatGPT nghiên cứu
thuật ngữ, viết định nghĩa và cung cấp đoạn chứng thực có ngữ cảnh. NHK chịu
trách nhiệm về cấu trúc, validation, danh tính, lưu trữ, quan hệ, trình bày và SEO.
Constitution §25.2 và các hợp đồng ACTIVE quy định quyền cho từng môi trường.

## 1. Bắt đầu và kiểm tra quyền

1. Kết nối MCP của nhakho.vn; gọi `nhk-v3/documentation-bootstrap`. Đọc `AGENTS.md`,
   `docs/constitution/READ_FIRST.md`, Constitution, Status Index, Execution
   State và hợp đồng Dictionary/MCP qua `nhk-v3/documentation-get`. Dùng
   `manifest_hash` và `documentation_version` vừa nhận làm checkpoint.
2. So sánh `source_revision`, `build_identity`, môi trường và bản tài liệu với
   release đã được nghiệm thu. Lấy schema đang phục vụ từ chính connector của
   phiên. Xác minh `project_build_enabled=false` trên Production trước khi ghi.
3. `nhk-v3/dictionary-profile`, `nhk-v3/dictionary-search`,
   `nhk-v3/dictionary-resolve` và `nhk-v3/dictionary-duplicate-audit` là đường
   kiểm tra chỉ đọc. Xác minh actor có `nhk_curate_dictionary`, runtime bật
   `NHK_DICTIONARY_EDITORIAL_ENABLED`, và `nhk-v3/capture-ingest` được chính
   connector hiện tại expose trước khi ghi. Vai trò administrator tự nó không
   chứng minh từng capability. Không dùng direct Dictionary writer, WordPress
   writer, SQL hoặc Project Build để thay thế.
4. Trên staging, bước ghi nghiệm thu cần phê duyệt cho phạm vi chính xác và
   packet do server ký. Dừng nếu phạm vi thiếu, hết hạn hoặc khác với đối
   tượng và thao tác đã duyệt.

## 2. Tạo và sửa từ vựng riêng tư

Đường ghi bình thường là **`nhk-v3/capture-ingest`**. Trên Production, một
Capture Dictionary chỉ có sáu trường đầu vào:
`idempotency_key`, `documentation_checkpoint`, `purpose=EDITORIAL`,
`intent=KNOWLEDGE_DELTA`, `text`, `dictionary_owner_plan`. Plan chỉ nhận
`operation` (`CREATE`, `ADD_FORM`, `ADD_SENSE`, `ENRICH`), `term`,
`preferred_form`, `form`, `definition`, `enrichment_field` và `context`.
`context` được planner giới hạn vào locale, lexical_locale, domain,
usage_scope, region, community, scope, term_type, usage_note và usage_notes.
Dùng một chuỗi hoặc danh sách ngắn cho usage_scope và danh sách ngắn cho
usage_notes. Từ chối khóa lạ hoặc kiểu sai trước khi tạo Capture. `CREATE`, `ADD_SENSE`,
`ENRICH` cần định nghĩa; `ADD_FORM` cần `form`. Server tự phân giải và lập
plan lại; client không cấp revision, owner ID hay quyết định trùng lặp.

Ví dụ **chỉ là cấu trúc**, không phải lệnh ghi được phê duyệt:

```json
{
  "idempotency_key": "dict-review-20261207-001",
  "documentation_checkpoint": {
    "manifest_hash": "<hash mới từ bootstrap>",
    "documentation_version": "<version mới từ bootstrap>"
  },
  "purpose": "EDITORIAL",
  "intent": "KNOWLEDGE_DELTA",
  "text": "<đoạn ghi nhận gốc có chứa thuật ngữ và ngữ cảnh sử dụng>",
  "dictionary_owner_plan": {
    "operation": "CREATE",
    "term": "<từ đã kiểm tra>",
    "definition": "<định nghĩa có phạm vi, đã biên tập>",
    "context": {"locale": "vi-VN", "domain": "horology"}
  }
}
```

Trước `CREATE`, tìm exact và kiểm tra Candidate/Entry/Sense cùng ngữ cảnh.
`nhk-v3/dictionary-search` chỉ trả các mục đã duyệt; kết quả rỗng không
chứng minh không có Candidate hoặc Draft. Dùng `dictionary-resolve`,
`dictionary-candidate-list` và duplicate audit để bổ sung kiểm tra; mơ hồ
thì giữ review, không tạo bản sao. `ADD_FORM` dùng `term` của Entry đã có và
`form` mới; `ADD_SENSE` dùng cùng `term` và một định nghĩa nghĩa khác đã được
phân biệt; `ENRICH` dùng `term`, `definition` và một `enrichment_field` hợp lệ.
`ADD_FORM` và `ENRICH` trên Production cần mục tiêu ở trạng thái draft.
Mục đã duyệt chuyển sang bước `DICTIONARY_PUBLICATION_REVIEW_REQUIRED`.
`ADD_SENSE` tạo nghĩa draft mới. Từ, cách gọi và ghi chú từ vựng đi qua
Dictionary. Owner khác xử lý nội dung thuộc phạm vi của mình.

Khi chỉ có một thuật ngữ, gọi `dictionary-resolve` trước. Với thuật ngữ
chưa xác định hoặc còn mơ hồ, gói `research_needs` cung cấp câu hỏi xác
định nghĩa và tìm chứng thực. Người biên tập vẫn cần kiểm tra bản nháp và
owner trước khi chọn thao tác ghi.

Dùng `dictionary-enrichment-audit` với `entry_id` hoặc `sense_id` và
`public_only=false` để đọc khoảng trống của hồ sơ hiện tại. Đối chiếu
`sense_revision` và `research_needs.fields` trong cùng gói. Chỉ nghiên cứu
các câu hỏi có trong `search_plan`. Trạng thái `UNAVAILABLE` yêu cầu xác
minh lại phép đọc. Mention được ghi nhận là chỉ dấu cách dùng, còn chất
lượng nguồn và căn cứ của từng nghĩa do biên tập viên xác minh.

Mẫu bổ sung cách dùng cho một nghĩa riêng tư:

```json
{
  "idempotency_key": "dict-enrich-20261207-001",
  "documentation_checkpoint": {
    "manifest_hash": "<hash mới từ bootstrap>",
    "documentation_version": "<version mới từ bootstrap>"
  },
  "purpose": "EDITORIAL",
  "intent": "KNOWLEDGE_DELTA",
  "text": "<đoạn chứng thực có chứa tên mục từ>",
  "dictionary_owner_plan": {
    "operation": "ENRICH",
    "term": "<tên đã phân giải>",
    "enrichment_field": "usage_note",
    "definition": "<lưu ý cách dùng mới>",
    "context": {"domain": "horology"}
  }
}
```


Sau mỗi lời gọi, đọc `capture_id` bằng `nhk-v3/capture-get`; lấy Entry/Sense ID
trong `diagnostics.dictionary_lexical_checkpoint.canonical_readback` hoặc
`diagnostics.dictionary_owner_apply.canonical_readback`, rồi gọi
`nhk-v3/dictionary-entry-get`. Candidate dùng
`nhk-v3/dictionary-candidate-get`. Đối chiếu UUID, revision, trạng thái,
preferred form, definition, context và Form; kiểm tra public projection riêng. Chỉ coi
`APPLIED`/`REUSED` là trạng thái owner khi canonical read-back phù hợp; Capture
hoặc transport thành công đơn lẻ chưa chứng minh tác vụ hoàn tất.

## 3. Batch, retry và lỗi

`nhk-v3/capture-ingest` nhận `dictionary_items` thay cho plan đơn lẻ: envelope
chỉ có `idempotency_key`, `documentation_checkpoint`, `dictionary_items`.
Mỗi item có `item_key` ASCII duy nhất (tối đa 80 ký tự), `text`, và
`dictionary_owner_plan`. Schema của bản này quy định 1–100 item mỗi batch.
Server tạo idempotency key `<batch-key>:<item-key>` và chạy từng item qua
Capture độc lập. Một item lỗi không rollback item đã thành công. Nên chia đợt
nhỏ để đọc lại và xử lý ambiguity, không gửi toàn bộ kho thuật ngữ một lần.

```json
{
  "idempotency_key": "dict-batch-reviewed-001",
  "documentation_checkpoint": {
    "manifest_hash": "<hash mới>",
    "documentation_version": "<version mới>"
  },
  "dictionary_items": [
    {"item_key": "term-001", "text": "<đoạn gốc chứa từ 1>", "dictionary_owner_plan": {"operation": "CREATE", "term": "<từ 1>", "definition": "<nghĩa 1>"}},
    {"item_key": "term-002", "text": "<đoạn gốc chứa từ 2>", "dictionary_owner_plan": {"operation": "CREATE", "term": "<từ 2>", "definition": "<nghĩa 2>"}}
  ]
}
```

Đọc từng `items[]`: outcome hiện có gồm `REUSED_EXISTING`, `NEW_CANDIDATE`,
`NEW_DRAFT`, `AMBIGUOUS`, `DUPLICATE`, `REVIEW_REQUIRED`, `APPLIED`, `BLOCKED`.
`BATCH_PROCESSED` chỉ nói vòng lặp đã chạy, không khẳng định từng item thành
công. Giữ nguyên batch key, item key và payload khi retry; payload đổi thì
dùng key mới sau khi tra cứu và phân giải lại. Checkpoint cũ phải bootstrap
lại. Mục `AMBIGUOUS`/`DUPLICATE` cần người biên tập quyết định; không retry
bằng tên mới chỉ để né kiểm tra. Mã lỗi quyền, activation, schema, hạ tầng và
read-back phải được báo riêng, không đổi thành kết quả rỗng.

## 4. Duyệt và xuất bản

Reviewer cần `nhk_approve_proposals` để duyệt hoặc xuất bản qua phương thức
lifecycle mà runtime đã nghiệm thu. Capture lexical
Production ban đầu cấm `publish`, Authority intent, relation, Media, Video,
Article và continuation trong cùng packet. Liên kết semantic phải qua owner
và Governance đã đăng ký; không viết Graph từ Dictionary. Khi cần xuất bản,
theo đúng curator/reviewer lifecycle và public eligibility của bản runtime
đã triển khai, rồi xác minh trang `/tu-dien/{slug}/` hoặc canonical owner được
delegate. Không tự suy ra rằng direct writer được expose là đường vận hành
MCP bình thường. Nếu chưa có workflow phê duyệt/xuất bản qua Capture được
nghiệm thu, báo **chưa khả dụng** cho bước đó.

## 5. Đọc lại và bàn giao

Dùng ID và revision trong receipt để đối chiếu Candidate bằng
`nhk-v3/dictionary-candidate-get`, Sense bằng `nhk-v3/dictionary-concept-get`
và ngữ cảnh bằng `nhk-v3/dictionary-mentions-list`, tùy kết quả mỗi item.
`nhk-v3/dictionary-enrichment-audit` kiểm tra Entry và Sense tương ứng khi
actor có quyền đọc. Sau khi xuất bản, kiểm tra điều kiện public và URL
canonical của cùng danh tính. Nếu read-back thiếu hoặc khác receipt, giữ
mục ở trạng thái cần xác minh và ghi rõ bước chưa đạt.
Constitution §25.2 yêu cầu nghiệm thu runtime và phê duyệt cutover cuối cùng
trước khi kích hoạt Production.

## 6. Form đa ngôn ngữ

Đọc ma trận quan hệ và nguồn trong
`docs/architecture/DICTIONARY_AUTHORING_DATA_CONTRACT.md`. Với bản dịch đã được
chứng thực của một nghĩa hiện có, dùng `ADD_FORM`. Giữ `term` là tên mục đã
phân giải, điền `form` bằng cách gọi đúng như nguồn, `context.lexical_locale`
bằng thẻ của cách gọi, và ghi đoạn chứa cả ngữ cảnh kỹ thuật vào `text`.
Ví dụ phần `dictionary_owner_plan` trong một Capture hoặc một mục batch:

```json
{
  "operation": "ADD_FORM",
  "term": "<tên mục tiếng Việt đã phân giải>",
  "form": "<cách gọi tiếng Đức do nguồn xác nhận>",
  "context": {"locale": "vi-VN", "lexical_locale": "de-CH", "domain": "<phạm vi của nghĩa>"}
}
```

Giữ biến thể vùng khi nguồn chứng minh phạm vi vùng, ví dụ `de-CH` cho tài
liệu tiếng Đức dùng ở Thụy Sĩ. Dùng `de` nếu nguồn chỉ chứng minh tiếng Đức.
Tra cứu lại theo Form và kiểm tra nó dẫn đến cùng Sense và URL. Khi hai
cách gọi chỉ giao nhau một phần về nghĩa, giữ đề xuất trong bước nghiên cứu.

## 7. Chuẩn bị gói đối chiếu Getty AAT

Phạm vi nguồn phải lấy từ nhánh AAT đã xem phạm vi và kiểm tra giấy phép.
Từ [Getty SPARQL](https://vocab.getty.edu/sparql), chọn nút con của nhánh
đồng hồ phù hợp, giữ URI nhánh trong biến `scope`, và tải kết quả SELECT thành
SPARQL JSON. Dùng đúng một đợt nhỏ có `concept`, `scope`, `label` có thẻ ngôn
ngữ, `note` tùy có và `broader` tùy có. Ví dụ khảo sát nhánh clocks:

```sparql
PREFIX aat:  <http://vocab.getty.edu/aat/>
PREFIX skos: <http://www.w3.org/2004/02/skos/core#>
PREFIX xl:   <http://www.w3.org/2008/05/skos-xl#>
PREFIX rdf:  <http://www.w3.org/1999/02/22-rdf-syntax-ns#>
SELECT DISTINCT ?concept ?scope ?label ?note ?broader WHERE {
  VALUES ?scope { aat:300041575 }
  ?concept skos:broader* ?scope ;
           (xl:prefLabel|xl:altLabel)/xl:literalForm ?label .
  OPTIONAL { ?concept skos:scopeNote/rdf:value ?note . FILTER(LANG(?note) = "en") }
  OPTIONAL { ?concept skos:broader ?broader . }
  FILTER(LANG(?label) IN ("vi", "en", "fr", "de"))
}
ORDER BY ?concept ?label ?note ?broader
LIMIT 1000
```

Chạy `php tools/dictionary-reference-review.php export.json SOURCE_VERSION
RETRIEVED_AT_UTC` trong runtime triển khai. `SOURCE_VERSION` là phiên bản
xuất bản của nguồn hoặc SHA-256 export nếu nguồn chưa cung cấp phiên bản.
Công cụ so khớp Form/Sense chỉ đọc và trả URI, nhánh, ngôn ngữ, scope note,
quan hệ cha, giấy phép, thời điểm truy xuất và dấu vân tay từng bản ghi.
So dấu vân tay giữa hai đợt để đưa bản ghi thay đổi trở lại vòng nghiên cứu.
Xác minh độc lập phạm vi và quyền tái sử dụng của tệp nguồn trước khi dùng.

Khi có Form/Sense rõ ràng, so sánh scope hai bên rồi đề xuất thao tác Capture
được hỗ trợ. Quan hệ phân cấp của AAT và các mức exact/close/broader/narrower
được bảo tồn trong gói nghiên cứu. Việc ghi chúng vào một quan hệ hoặc trường
canonical cần hợp đồng và quy trình phê duyệt tương ứng. Bản ghi tham chiếu
thiếu chứng thực, thiếu giấy phép, hoặc có nhiều đích phù hợp cần reviewer
xử lý trước khi tạo Candidate hoặc đề xuất làm giàu.
