<?php

namespace App\Console\Commands;

use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSubmissionHistory;
use App\Models\FormSubmissions;
use App\Models\FormSubmissionValue;
use App\Models\Organization;
use App\Models\Tsm_has_Org;
use App\Models\User;
use App\Models\User_detail;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * นำเข้าข้อมูลแบบฟอร์มย้อนหลังจาก Excel ที่มีหัวตารางรูปแบบเดียวกับไฟล์ export ของระบบ
 * (หัวตาราง 2 แถว: แถว 1 = ชื่อ field หรือชื่อ subform, แถว 2 = ชื่อ field ย่อยของ subform, ข้อมูลเริ่มแถว 3)
 *
 * - จับคู่คอลัมน์กับ FormField ด้วยชื่อ (ไม่สนช่องว่าง) จึงใช้ได้ทุก environment โดยไม่ต้องรู้ field id
 * - คอลัมน์ข้อมูลรถ/พนักงาน ใช้หารถ (หมวด + เลขทะเบียน) และพนักงาน (เลขบัตรประชาชน) ภายใน org เท่านั้น
 * - บันทึก submission + value + history แบบเดียวกับ DocumentController::store แต่ created_at เป็นวันที่ในไฟล์
 * - ตรวจทั้งไฟล์ก่อน ถ้ามีแถวผิดพลาดแม้แถวเดียวจะไม่บันทึกอะไรเลย และบันทึกทั้งไฟล์ใน transaction เดียว
 * - แถวที่มีอยู่แล้ว (ฟอร์ม, org, created_at, รถ, พนักงาน เดียวกัน) จะถูกข้าม รันซ้ำได้โดยไม่เกิดข้อมูลซ้ำ
 */
class ImportLegacySubmissions extends Command
{
    protected $signature = 'app:import-legacy-submissions
        {org : id ขององค์กร (organizations.id)}
        {form : id ของแบบฟอร์มหลัก (forms.id)}
        {file : path ของไฟล์ .xlsx}
        {--submitted-by= : username ของผู้บันทึก (TSM ที่ผูกกับ org หรือผู้ใช้ใน org)}
        {--default-time=07:00 : เวลาของ created_at เมื่อไม่ได้ระบุ --time-column}
        {--time-column= : ชื่อคอลัมน์ที่ใช้เป็นเวลาของ created_at เช่น "เวลาที่ทำ ROLL CALL"}
        {--keep-job-number : ไม่แปลงหมายเลขงาน พ.ศ. (2569MMDD-xxxx) เป็น ค.ศ.}
        {--dry-run : ตรวจและสรุปผลเท่านั้น ไม่บันทึก}
        {--force : บันทึกโดยไม่ถามยืนยัน (ใช้ตอนรันแบบไม่มีคนตอบ)}';

    protected $description = 'นำเข้าข้อมูลแบบฟอร์มย้อนหลังจากไฟล์ Excel (รูปแบบเดียวกับไฟล์ export) ให้กับองค์กร';

    /** คอลัมน์ที่ไม่ใช่ field ของฟอร์ม (มาจากข้อมูลรถ/พนักงาน หรือเป็นลำดับ/วันที่) */
    private const META_COLUMNS = [
        'ลำดับ', 'วันที่',
        'หมวดทะเบียนรถ', 'เลขทะเบียนรถ', 'จังหวัดที่จดทะเบียน', 'ยี่ห้อ', 'ลักษณะ/มาตรฐาน', 'ประเภทของรถ',
        'บริษัทประกันภัย', 'ประเภทประกันภัย',
        'ชื่อพนักงาน', 'นามสกุล', 'เลขประจำตัวประชาชน',
    ];

    private const JOB_NUMBER_LABELS = ['หมายเลขงาน', 'เลขงาน'];

    public function handle(): int
    {
        $org = Organization::find($this->argument('org'));
        $form = Form::find($this->argument('form'));
        $file = $this->argument('file');

        if (! $org || ! $form) {
            $this->error('ไม่พบองค์กรหรือแบบฟอร์มที่ระบุ');

            return self::FAILURE;
        }
        if (! is_file($file)) {
            $this->error("ไม่พบไฟล์: {$file}");

            return self::FAILURE;
        }

        $submitter = $this->resolveSubmitter($org);
        if (! $submitter) {
            return self::FAILURE;
        }

        $this->info("องค์กร: #{$org->id} {$org->name}");
        $this->info("แบบฟอร์ม: #{$form->id} {$form->title} (เลือกรถ: ".($form->select_vehicle ? 'ใช่' : 'ไม่').', เลือกพนักงาน: '.($form->select_user ? 'ใช่' : 'ไม่').')');
        $this->info("ผู้บันทึก: #{$submitter->id} {$submitter->username}");
        $this->info("ไฟล์: {$file}");

        [$headers, $rows] = $this->readSheet($file);
        [$columnMap, $headerErrors] = $this->mapColumns($form, $headers);

        if ($headerErrors) {
            $this->error('หัวตารางไม่ตรงกับแบบฟอร์ม:');
            foreach ($headerErrors as $e) {
                $this->line("  - {$e}");
            }

            return self::FAILURE;
        }

        [$planned, $rowErrors, $duplicates] = $this->planRows($org, $form, $columnMap, $headers, $rows);

        $this->newLine();
        $this->info('แถวข้อมูลทั้งหมด: '.count($rows));
        $this->info('พร้อมนำเข้า: '.count($planned));
        $this->info('ข้ามเพราะมีอยู่แล้ว: '.count($duplicates));
        $this->info('ผิดพลาด: '.count($rowErrors));

        if ($planned) {
            $dates = array_column($planned, 'created_at');
            $this->info('ช่วงวันที่: '.min($dates)->format('Y-m-d H:i').' ถึง '.max($dates)->format('Y-m-d H:i'));
            $this->printSample($planned[0], $columnMap);
        }

        foreach (array_slice($duplicates, 0, 10) as $d) {
            $this->line("  ข้าม: {$d}");
        }
        foreach ($rowErrors as $e) {
            $this->error("  {$e}");
        }

        if ($rowErrors) {
            $this->error('มีแถวผิดพลาด จึงไม่บันทึกข้อมูลใด ๆ กรุณาแก้ไฟล์แล้วรันใหม่');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->warn('dry-run: ไม่ได้บันทึกข้อมูล');

            return self::SUCCESS;
        }
        if (! $planned) {
            $this->info('ไม่มีข้อมูลใหม่ให้นำเข้า');

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm('ยืนยันบันทึก '.count($planned).' รายการ?')) {
            $this->warn('ยกเลิก');

            return self::FAILURE;
        }

        $ids = DB::transaction(fn () => array_map(fn ($p) => $this->store($org, $form, $submitter, $p), $planned));

        $this->info('บันทึกสำเร็จ '.count($ids).' รายการ (form_submissions.id '.min($ids).' - '.max($ids).')');

        return self::SUCCESS;
    }

    private function resolveSubmitter(Organization $org): ?User
    {
        $username = $this->option('submitted-by');
        if (! $username) {
            $this->error('ต้องระบุ --submitted-by=<username>');

            return null;
        }

        $user = User::where('username', $username)->first();
        if (! $user) {
            $this->error("ไม่พบผู้ใช้ {$username}");

            return null;
        }

        $belongs = $user->is_tsm
            ? Tsm_has_Org::where('tsm_id', $user->id)->where('org_id', $org->id)->exists()
            : (string) optional($user->userDetail)->org === (string) $org->id;

        if (! $belongs) {
            $this->error("ผู้ใช้ {$username} ไม่ได้อยู่ใน หรือไม่ได้ผูกกับองค์กร #{$org->id}");

            return null;
        }

        return $user;
    }

    /**
     * อ่านหัวตาราง 2 แถว (เติมชื่อกลุ่มของ cell ที่ merge ไปทางขวา) และแถวข้อมูลตั้งแต่แถว 3
     *
     * @return array{0: array<int, array{group: string, sub: ?string}>, 1: array<int, array{line: int, cells: array<int, mixed>}>}
     */
    private function readSheet(string $file): array
    {
        $sheet = IOFactory::load($file)->getActiveSheet();
        $maxCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $headers = [];
        $group = null;
        for ($c = 1; $c <= $maxCol; $c++) {
            $top = $this->clean($sheet->getCell([$c, 1])->getValue());
            $sub = $this->clean($sheet->getCell([$c, 2])->getValue());
            if ($top !== '') {
                $group = $top;
            }
            $headers[$c] = ['group' => $top !== '' ? $top : (string) $group, 'sub' => $sub !== '' ? $sub : null];
        }

        $rows = [];
        for ($r = 3, $last = $sheet->getHighestDataRow(); $r <= $last; $r++) {
            $cells = [];
            for ($c = 1; $c <= $maxCol; $c++) {
                $cell = $sheet->getCell([$c, $r]);
                $value = $cell->getValue();
                if (is_numeric($value) && ExcelDate::isDateTime($cell)) {
                    $value = Carbon::instance(ExcelDate::excelToDateTimeObject($value));
                }
                $cells[$c] = $value instanceof Carbon ? $value : $this->clean($value);
            }
            if (array_filter($cells, fn ($v) => $v !== '' && $v !== null)) {
                $rows[] = ['line' => $r, 'cells' => $cells];
            }
        }

        return [$headers, $rows];
    }

    /**
     * จับคู่แต่ละคอลัมน์กับ field ของฟอร์ม (หรือ field ของ subform ผ่านชื่อกลุ่ม)
     *
     * @return array{0: array<int, FormField>, 1: string[]}
     */
    private function mapColumns(Form $form, array $headers): array
    {
        $topFields = FormField::where('form_id', $form->id)->orderBy('order_number')->get();
        $byKey = [];
        foreach ($topFields as $f) {
            if ($f->type === 'subform') {
                foreach (FormField::where('form_id', $f->subform_id)->orderBy('order_number')->get() as $sf) {
                    $byKey[$this->key($f->label).'|'.$this->key($sf->label)] = $sf;
                }
            } else {
                $byKey[$this->key($f->label)] = $f;
            }
        }

        $meta = array_map(fn ($m) => $this->key($m), self::META_COLUMNS);
        $map = [];
        $errors = [];
        foreach ($headers as $c => $h) {
            $k = $h['sub'] !== null ? $this->key($h['group']).'|'.$this->key($h['sub']) : $this->key($h['group']);
            if (isset($byKey[$k])) {
                $map[$c] = $byKey[$k];
            } elseif ($h['sub'] === null && in_array($k, $meta, true)) {
                continue;
            } else {
                $errors[] = 'คอลัมน์ '.$c.' "'.$h['group'].($h['sub'] ? ' / '.$h['sub'] : '').'" ไม่พบ field ที่ตรงกัน';
            }
        }

        $mappedIds = array_map(fn ($f) => $f->id, $map);
        foreach ($byKey as $k => $f) {
            if (! in_array($f->id, $mappedIds, true)) {
                $this->warn("field \"{$f->label}\" (#{$f->id}) ไม่มีในไฟล์ จะเว้นว่าง");
            }
        }
        if (count($mappedIds) !== count(array_unique($mappedIds))) {
            $errors[] = 'มีหลายคอลัมน์จับคู่กับ field เดียวกัน';
        }

        return [$map, $errors];
    }

    /**
     * ตรวจทุกแถวและเตรียมข้อมูลที่จะบันทึก
     *
     * @return array{0: array<int, array>, 1: string[], 2: string[]}
     */
    private function planRows(Organization $org, Form $form, array $columnMap, array $headers, array $rows): array
    {
        $col = function (string $name) use ($headers) {
            foreach ($headers as $c => $h) {
                if ($h['sub'] === null && $this->key($h['group']) === $this->key($name)) {
                    return $c;
                }
            }

            return null;
        };
        $dateCol = $col('วันที่');
        $timeCol = $this->option('time-column') ? $col($this->option('time-column')) : null;
        $catCol = $col('หมวดทะเบียนรถ');
        $plateCol = $col('เลขทะเบียนรถ');
        $citizenCol = $col('เลขประจำตัวประชาชน');

        $errors = [];
        if (! $dateCol) {
            $errors[] = 'ไม่พบคอลัมน์ "วันที่"';
        }
        if ($this->option('time-column') && ! $timeCol) {
            $errors[] = 'ไม่พบคอลัมน์เวลา "'.$this->option('time-column').'"';
        }
        if ($form->select_vehicle && (! $catCol || ! $plateCol)) {
            $errors[] = 'แบบฟอร์มต้องเลือกรถ แต่ไม่พบคอลัมน์ "หมวดทะเบียนรถ" / "เลขทะเบียนรถ"';
        }
        if ($form->select_user && ! $citizenCol) {
            $errors[] = 'แบบฟอร์มต้องเลือกพนักงาน แต่ไม่พบคอลัมน์ "เลขประจำตัวประชาชน"';
        }
        if ($errors) {
            return [[], $errors, []];
        }

        $vehicles = Vehicle::where('org_id', $org->id)->get()
            ->keyBy(fn ($v) => $this->key($v->license_category).'|'.$this->key($v->license_plate));
        $users = User_detail::where('org', $org->id)->get()->keyBy(fn ($u) => $this->key($u->citizen_id));
        // ลายเซ็นของรายการที่มีอยู่แล้ว (โหลดครั้งเดียว แทนการ query ทีละแถว)
        $existing = FormSubmissions::where('form_id', $form->id)->where('org', $org->id)
            ->get(['created_at', 'vehicle_id', 'user_id'])
            ->mapWithKeys(fn ($s) => [$s->created_at->format('Y-m-d H:i:s').'|'.$s->vehicle_id.'|'.$s->user_id => true]);

        $planned = [];
        $duplicates = [];
        $seen = [];
        foreach ($rows as $row) {
            $cells = $row['cells'];
            $line = "แถว {$row['line']}";

            $date = $this->parseDate($cells[$dateCol]);
            if (! $date) {
                $errors[] = "{$line}: อ่านวันที่ \"{$cells[$dateCol]}\" ไม่ได้";

                continue;
            }
            $time = $timeCol ? $cells[$timeCol] : $this->option('default-time');
            if (! preg_match('/^(\d{1,2})[:.](\d{2})$/', (string) $time, $m) || (int) $m[1] > 23) {
                $errors[] = "{$line}: อ่านเวลา \"{$time}\" ไม่ได้";

                continue;
            }
            $createdAt = $date->copy()->setTime((int) $m[1], (int) $m[2]);

            $vehicleId = null;
            if ($form->select_vehicle) {
                $v = $vehicles->get($this->key($cells[$catCol]).'|'.$this->key($cells[$plateCol]));
                if (! $v) {
                    $errors[] = "{$line}: ไม่พบรถ {$cells[$catCol]}-{$cells[$plateCol]} ในองค์กร";

                    continue;
                }
                $vehicleId = $v->id;
            }

            $userId = null;
            if ($form->select_user) {
                $u = $users->get($this->key($cells[$citizenCol]));
                if (! $u) {
                    $errors[] = "{$line}: ไม่พบพนักงานเลขบัตร ...".substr((string) $cells[$citizenCol], -4).' ในองค์กร';

                    continue;
                }
                $userId = $u->user_id;
            }

            $values = [];
            foreach ($columnMap as $c => $field) {
                $value = $this->convertValue($field, $cells[$c]);
                if ($value === null) {
                    continue;
                }
                $values[$field->id] = $value;
            }

            $sig = $createdAt->format('Y-m-d H:i:s').'|'.$vehicleId.'|'.$userId;
            if (isset($seen[$sig])) {
                $errors[] = "{$line}: ซ้ำกับ{$seen[$sig]} (วันเวลา รถ และพนักงานเดียวกัน)";

                continue;
            }
            $seen[$sig] = $line;

            if (isset($existing[$sig])) {
                $duplicates[] = "{$line} ({$createdAt->format('Y-m-d H:i')})";

                continue;
            }

            $planned[] = ['line' => $row['line'], 'created_at' => $createdAt, 'user_id' => $userId, 'vehicle_id' => $vehicleId, 'values' => $values];
        }

        return [$planned, $errors, $duplicates];
    }

    /** แปลงค่าตามชนิด field คืน null เมื่อไม่ต้องบันทึก */
    private function convertValue(FormField $field, mixed $value): ?string
    {
        if ($value instanceof Carbon) {
            return $field->type === 'date' ? $value->format('Y-m-d') : $value->format('Y-m-d H:i');
        }
        $value = (string) $value;
        if ($value === '') {
            return null;
        }

        if ($field->type === 'date') {
            return optional($this->parseDate($value))->format('Y-m-d') ?? $value;
        }
        if ($field->type === 'number') {
            $n = str_replace(',', '', $value);

            return is_numeric($n) ? $n : null; // เช่น "-" = ไม่มีข้อมูล
        }
        if (! $this->option('keep-job-number')
            && ($field->type === 'job_number' || in_array($this->key($field->label), array_map(fn ($l) => $this->key($l), self::JOB_NUMBER_LABELS), true))
            && preg_match('/^(25\d{2})(\d{4}-\d+)$/', $value, $m)) {
            return ((int) $m[1] - 543).$m[2];
        }

        return $value;
    }

    /** รองรับ d-m-Y, d/m/Y (พ.ศ. หรือ ค.ศ.), Y-m-d และวันที่จาก Excel */
    private function parseDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy()->startOfDay();
        }
        $value = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})$/', $value, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        if ($y > 2400) {
            $y -= 543;
        }
        if (! checkdate($mo, $d, $y)) {
            return null;
        }

        return Carbon::create($y, $mo, $d, 0, 0, 0);
    }

    private function store(Organization $org, Form $form, User $submitter, array $p): int
    {
        $at = $p['created_at'];

        $submission = (new FormSubmissions)->forceFill([
            'submission_id' => (string) Str::uuid(),
            'form_id' => $form->id,
            'user_id' => $p['user_id'],
            'vehicle_id' => $p['vehicle_id'],
            'submitted_by' => $submitter->id,
            'status' => 1,
            'org' => $org->id,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        $submission->save();

        // insert ทีละแถวของ Excel (FormSubmissionValue ไม่มี event/observer จึง bulk insert ได้)
        FormSubmissionValue::insert(array_map(fn ($fieldId, $value) => [
            'submission_id' => $submission->id,
            'field_id' => $fieldId,
            'value' => $value,
            'submitted_by' => $submitter->id,
            'created_at' => $at,
            'updated_at' => $at,
        ], array_keys($p['values']), $p['values']));

        (new FormSubmissionHistory)->forceFill([
            'submission_id' => $submission->id,
            'user_id' => $submitter->id,
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        return $submission->id;
    }

    private function printSample(array $p, array $columnMap): void
    {
        $labels = [];
        foreach ($columnMap as $f) {
            $labels[$f->id] = $f->label;
        }
        $this->newLine();
        $this->info("ตัวอย่าง (แถว {$p['line']}): created_at={$p['created_at']->format('Y-m-d H:i')} user_id=".($p['user_id'] ?? '-').' vehicle_id='.($p['vehicle_id'] ?? '-'));
        foreach ($p['values'] as $fid => $v) {
            $this->line("  #{$fid} {$labels[$fid]} = ".Str::limit($v, 70));
        }
    }

    /** ตัดช่องว่าง/อักขระช่องว่างพิเศษ (เช่น NBSP) หัวท้าย */
    private function clean(mixed $value): string
    {
        return trim(preg_replace('/[\s\x{00A0}\x{200B}]+/u', ' ', (string) $value));
    }

    /** คีย์สำหรับเทียบชื่อ: ไม่สนช่องว่างและตัวพิมพ์ */
    private function key(mixed $value): string
    {
        return mb_strtolower(preg_replace('/[\s\x{00A0}\x{200B}]+/u', '', (string) $value));
    }
}
