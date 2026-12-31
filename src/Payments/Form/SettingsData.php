<?php

declare(strict_types=1);

namespace App\Payments\Form;

use App\Account\Entity\Teacher;
use App\Credits\Entity\CreditGrant;
use App\Credits\Form\GrantData;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Service\Code\Iban;
use App\Payments\Service\Code\PaymentText;
use App\Payments\Service\PaymentProfileData;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * What the payment settings page submits. The rules that need two fields are in validateAccount():
 * a Swiss or Liechtenstein account takes CHF or EUR and needs the address for the QR-bill, a German
 * or Austrian one takes EUR only. Whatever passes here, Service\Code\PaymentCodes can make a code of.
 */
final class SettingsData
{
    public const COUNTRIES = ['CH', 'LI', 'DE', 'AT'];
    public const CURRENCIES = ['CHF', 'EUR'];

    #[Assert\NotBlank(message: 'payments.settings.lessons.out_of_range')]
    #[Assert\Range(notInRangeMessage: 'payments.settings.lessons.out_of_range', min: 1, max: GrantData::OTHER_MAX)]
    public ?int $lessons = CreditGrant::DEFAULT_QUANTITY;

    #[Assert\NotBlank(message: 'payments.settings.price.blank')]
    public ?string $price = null;

    #[Assert\NotBlank(message: 'payments.settings.currency.blank')]
    public ?string $currency = null;

    #[Assert\NotBlank(message: 'payments.settings.holder.blank', normalizer: 'trim')]
    #[Assert\Length(max: PaymentProfile::HOLDER_MAX, maxMessage: 'payments.settings.too_long')]
    public ?string $holder = null;

    #[Assert\NotBlank(message: 'payments.settings.iban.blank')]
    public ?string $iban = null;

    #[Assert\Length(max: PaymentProfile::STREET_MAX, maxMessage: 'payments.settings.too_long')]
    public ?string $street = null;

    #[Assert\Length(max: PaymentProfile::HOUSE_NUMBER_MAX, maxMessage: 'payments.settings.too_long')]
    public ?string $houseNumber = null;

    #[Assert\Length(max: PaymentProfile::POSTAL_CODE_MAX, maxMessage: 'payments.settings.too_long')]
    public ?string $postalCode = null;

    #[Assert\Length(max: PaymentProfile::TOWN_MAX, maxMessage: 'payments.settings.too_long')]
    public ?string $town = null;

    #[Assert\NotBlank(message: 'payments.settings.country.blank')]
    public ?string $country = null;

    /**
     * An empty form with what the account already tells: the name, and country and currency from the time zone.
     */
    public static function forNew(Teacher $teacher): self
    {
        $data = new self();
        $data->holder = $teacher->getDisplayName();
        $data->country = match ($teacher->getTimezone()) {
            'Europe/Berlin', 'Europe/Busingen' => 'DE',
            'Europe/Vienna' => 'AT',
            'Europe/Vaduz' => 'LI',
            default => 'CH',
        };
        $data->currency = \in_array($data->country, ['CH', 'LI'], true) ? 'CHF' : 'EUR';

        return $data;
    }

    public static function fromProfile(PaymentProfile $profile): self
    {
        $data = new self();
        $data->lessons = $profile->getLessons();
        $data->price = Price::typed($profile->getAmount());
        $data->currency = $profile->getCurrency();
        $data->holder = $profile->getHolder();
        $data->iban = Iban::format($profile->getIban());
        $data->street = $profile->getStreet();
        $data->houseNumber = $profile->getHouseNumber();
        $data->postalCode = $profile->getPostalCode();
        $data->town = $profile->getTown();
        $data->country = $profile->getCountry();

        return $data;
    }

    #[Assert\Callback]
    public function validatePrice(ExecutionContextInterface $context): void
    {
        if (null !== $this->price && '' !== $this->price && null === Price::cents($this->price)) {
            $context->buildViolation('payments.settings.price.invalid')->atPath('price')->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateAccount(ExecutionContextInterface $context): void
    {
        if (null === $this->iban || '' === $this->iban) {
            return;
        }
        $iban = Iban::normalise($this->iban);
        if (null === $iban) {
            $context->buildViolation('payments.settings.iban.invalid')->atPath('iban')->addViolation();

            return;
        }
        if (!\in_array(substr($iban, 0, 2), self::COUNTRIES, true)) {
            $context->buildViolation('payments.settings.iban.country')->atPath('iban')->addViolation();

            return;
        }
        // The codes hold Latin letters only: something must be left of the name when others are taken out.
        $isSwiss = Iban::isSwiss($iban);
        $holder = trim($this->holder ?? '');
        if ('' !== $holder && '' === ($isSwiss ? PaymentText::swiss($holder, PaymentProfile::HOLDER_MAX) : PaymentText::sepa($holder, PaymentProfile::HOLDER_MAX))) {
            $context->buildViolation('payments.settings.latin')->atPath('holder')->addViolation();
        }
        if (!$isSwiss) {
            if ('EUR' !== $this->currency && null !== $this->currency) {
                $context->buildViolation('payments.settings.currency.eur_only')->atPath('currency')->addViolation();
            }

            return;
        }
        if (Iban::isQrIban($iban) && 'EUR' === $this->currency) {
            $context->buildViolation('payments.settings.currency.qr_iban')->atPath('currency')->addViolation();
        }
        // Without the country prefix some people write ("CH-8001"): a prefix alone is no postal code.
        $postalCode = preg_replace('/^[A-Z]{1,3}-/i', '', trim($this->postalCode ?? '')) ?? '';
        foreach (['street' => $this->street, 'postalCode' => $postalCode, 'town' => $this->town] as $field => $value) {
            if ('' === trim($value ?? '')) {
                $context->buildViolation('payments.settings.address_blank')->atPath($field)->addViolation();
            } elseif ('street' !== $field && '' === PaymentText::swiss((string) $value, PaymentProfile::TOWN_MAX)) {
                $context->buildViolation('payments.settings.latin')->atPath($field)->addViolation();
            }
        }
    }

    /**
     * Only for a valid form.
     */
    public function toProfileData(): PaymentProfileData
    {
        return new PaymentProfileData(
            trim((string) $this->holder),
            trim((string) $this->street),
            trim((string) $this->houseNumber),
            trim((string) $this->postalCode),
            trim((string) $this->town),
            (string) $this->country,
            Iban::normalise((string) $this->iban) ?? throw new \LogicException('The form is valid.'),
            (string) $this->currency,
            (int) $this->lessons,
            Price::cents((string) $this->price) ?? throw new \LogicException('The form is valid.'),
        );
    }
}
