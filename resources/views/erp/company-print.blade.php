<div class="company-print">
    <strong>{{ config('erp.company.name') }}</strong>
    @if(config('erp.company.address'))<p>{{ config('erp.company.address') }}</p>@endif
    @if(config('erp.company.contact'))<p>{{ config('erp.company.contact') }}</p>@endif
    @if(($paymentDocument ?? false) && config('erp.company.payment_instructions'))<p>{{ config('erp.company.payment_instructions') }}</p>@endif
</div>
