<?php

namespace Sibooking\Vendor\Spatie\IcalendarGenerator\Properties;

use Sibooking\Vendor\Spatie\IcalendarGenerator\ValueObjects\BinaryValue;

final class BinaryProperty extends Property
{
    private BinaryValue $binaryValue;

    public static function create(string $name, BinaryValue $binaryValue): BinaryProperty
    {
        return new self($name, $binaryValue);
    }

    public function __construct(string $name, BinaryValue $binaryValue)
    {
        $this->name = $name;
        $this->binaryValue = $binaryValue;

        if ($this->binaryValue->fmttype) {
            $this->addParameter(Parameter::create('FMTTYPE', $this->binaryValue->fmttype));
        }

        $this->addParameter(Parameter::create('ENCODING', 'BASE64'));
        $this->addParameter(Parameter::create('VALUE', 'BINARY'));
    }

    public function getValue(): string
    {
        return $this->binaryValue->data;
    }

    public function getOriginalValue(): BinaryValue
    {
        return $this->binaryValue;
    }
}
