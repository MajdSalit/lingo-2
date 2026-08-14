<style>
    body { font-family: 'dejavu sans', sans-serif; direction: rtl; text-align: right; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
    th, td { border: 1px solid #000; padding: 8px; text-align: center; }
    .section-title { background-color: #d9d9d9; font-weight: bold; font-size: 18px; padding: 10px; }
</style>

<h1>مستخلص رواتب شهر {{ $monthString }}</h1>

<div class="section-title">موظفين راتب ثابت</div>
<table>
    <thead>
        <tr>
            <th>الأسم</th>
            <th>راتب الموظف</th>
            <th>سلف</th>
            <th>الخصومات</th>
            <th>صافي بعد حسم السلف</th>
        </tr>
    </thead>
    <tbody>
        @foreach($employees as $emp)
        <tr>
            <td>{{ $emp->employee->user->name }}</td>
            <td>{{ number_format($emp->base_salary) }}</td>
            <td>{{ number_format($emp->advances ?? 0) }}</td>
            <td>{{ number_format($emp->total_deductions) }}</td>
            <td>{{ number_format($emp->net_pay) }}</td>
        </tr>
        @endforeach
    </tbody>
</table>

<div class="section-title">مكافئات الموظفين</div>
<div class="section-title">رواتب الأساتذة (الجلسات)</div>