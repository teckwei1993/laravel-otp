<?php

namespace Teckwei1993\Otp\Rules;

use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Teckwei1993\Otp\OtpFacade as Otp;

// Laravel 9 uses the original Rule contract.
if (interface_exists(ValidationRule::class)) {
    interface OtpValidationContract extends ValidationRule
    {
    }
} else {
    interface OtpValidationContract extends Rule
    {
    }
}

class OtpValidate implements OtpValidationContract
{
    protected $identifier;
    protected $options;
    protected $attribute;
    protected $error;

    public function __construct(?string $identifier = null, array $options = [])
    {
        $this->identifier = $identifier ?? session()->getId();
        $this->options = $options;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!$this->passes($attribute, $value)) {
            $fail($this->message());
        }
    }

    public function passes($attribute, $value): bool
    {
        if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
            $this->attribute = $attribute;
            $this->error = 'invalid';

            return false;
        }

        $result = Otp::validate($this->identifier, $value, $this->options);
        if($result->status !== true){
            $this->attribute = $attribute;
            $this->error = $result->error;
            return false;
        }

        return true;
    }

    public function message(): string
    {
        return __('otp::messages.'.$this->error, [
            'attribute' => $this->attribute
        ]);
    }
}
