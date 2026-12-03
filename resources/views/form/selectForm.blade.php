@extends('layouts.app')

@section('content')
    @php
        // ถ้าไม่มีสิทธิ์ทั้งสองอย่าง (เข้าผ่าน URL ตรง) ให้แสดงทั้งสองปุ่มเหมือนพฤติกรรมเดิม
        $showFill = $canFill || !$canTable;
        $showTable = $canTable || !$canFill;
        $askChoice = $showFill && $showTable;

        $header_colors = ['#007bff', '#28a745', '#fd7e14', '#6f42c1', '#e83e8c'];
        $cate_icons = ['bi-truck', 'bi-person', 'bi-sign-merge-left', 'bi-box-seam', 'bi-exclamation-triangle'];
    @endphp
    <div class="">
        <div class="row justify-content-center">
            <div class="px-2 px-md-5">
                <div class="card">
                    <div class="card-header">
                        <div class="d-flex justify-content-between">
                            <p class="mb-0 page-title">{{ __('เอกสารแบบฟอร์ม - หมวดหมู่เอกสาร') }}</p>
                        </div>
                    </div>

                    <div class="card-body px-2 px-md-4 px-xl-5">
                        @if (session('success'))
                            <div class="alert alert-success" role="alert">
                                {{ session('success') }}
                            </div>
                        @endif
                        <div class="row">
                            @forelse ($categories as $cate)
                                @php
                                    // ผูกสี/ไอคอนกับ id หมวดหมู่ ไม่ใช่ลำดับ เพื่อไม่ให้เลื่อนเมื่อมีหมวดถูกซ่อน
                                    $styleIndex = max($cate->id - 1, 0) % 5;
                                @endphp
                                {{-- 2 คอลัมน์เฉพาะจอกว้าง (lg ขึ้นไป) จอแท็บเล็ต/มือถือให้เต็มแถว ไม่งั้นการ์ดแคบจนชื่อฟอร์มตัดหลายบรรทัด --}}
                                <div class="col-12 col-lg-6 mb-3 mb-md-4">
                                    <div class="card h-100">
                                        <div class="card-header fs-5 text-white"
                                            style="background-color: {{ $header_colors[$styleIndex] }};">
                                            <i class="bi {{ $cate_icons[$styleIndex] }} fs-4 me-2"></i> {{ $cate->name }}
                                        </div>
                                        <div class="card-body p-2 p-md-3">
                                            @foreach ($cate->visibleForms as $form)
                                                @php
                                                    $fillUrl = route('document.fill-out', ['form_id' => $form->form_id]);
                                                    $tableUrl = route('document.table', ['form_id' => $form->form_id]);
                                                @endphp
                                                <a @if ($askChoice) href="#" data-bs-toggle="modal"
                                                    data-bs-target="#formActionModal" data-title="{{ $form->title }}"
                                                    data-fill-url="{{ $fillUrl }}" data-table-url="{{ $tableUrl }}"
                                                    @else href="{{ $showFill ? $fillUrl : $tableUrl }}" @endif>
                                                    <div class="rounded p-2 mb-2 hover-bg-primary form-item text-dark d-flex align-items-start gap-2">
                                                        <i class="bi bi-card-checklist flex-shrink-0"></i>
                                                        <span>{{ $form->title }}</span>
                                                    </div>
                                                </a>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            @empty
                                <div class="col-12 text-center text-muted py-5">
                                    ยังไม่มีแบบฟอร์มที่คุณเข้าถึงได้
                                </div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if ($askChoice)
        <div class="modal fade" id="formActionModal" tabindex="-1" aria-labelledby="formActionModalLabel"
            aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h1 class="modal-title fs-5" id="formActionModalLabel"></h1>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-muted mb-3">ต้องการทำอะไรกับแบบฟอร์มนี้</p>
                        <div class="d-grid gap-2">
                            <a href="#" id="formActionFill" class="btn btn-primary btn-lg">
                                <i class="bi bi-ui-checks me-2"></i>ทำแบบฟอร์มใหม่
                            </a>
                            <a href="#" id="formActionTable" class="btn btn-outline-success btn-lg">
                                <i class="bi bi-table me-2"></i>ไปทะเบียนเอกสาร
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script>
            document.getElementById('formActionModal').addEventListener('show.bs.modal', function(event) {
                const link = event.relatedTarget;
                document.getElementById('formActionModalLabel').textContent = link.dataset.title;
                document.getElementById('formActionFill').href = link.dataset.fillUrl;
                document.getElementById('formActionTable').href = link.dataset.tableUrl;
            });
        </script>
    @endif

    <style>
        #documentPage {
            background-color: var(--main-color);
        }

        .hover-bg-primary:hover {
            background-color: #ddf2fc !important;
        }

        .hover-bg-primary {
            border: 1px solid #b8b8b8 !important;
        }

        .page-title {
            font-size: 1.25rem;
        }

        .form-item {
            font-size: 1rem;
            min-height: 44px; /* ขนาดกดง่ายบนจอสัมผัส */
        }

        @media (min-width: 768px) {
            .page-title {
                font-size: 1.5rem;
            }

            .form-item {
                font-size: 1.25rem;
            }
        }
    </style>
@endsection
