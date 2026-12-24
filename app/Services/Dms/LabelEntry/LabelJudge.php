<?php

namespace App\Services\Dms\LabelEntry;

/**
 * Decides whether a label is certain enough to enter, or is for a person.
 *
 * Every check that fails sends it to a person with the reason in plain words.
 * Nothing is guessed: not a digit, not a town, not how it goes. Pure.
 */
final class LabelJudge
{
    /** Above this somebody looks first. A misread digit here is a day's takings. */
    private const LARGE = 25_000;

    /** @param list<string> $otherCouriers words that name another way of sending */
    public function __construct(private readonly PlaceRule $places, private readonly array $otherCouriers) {}

    public function judge(Reading $label, ClientRule $client): Verdict
    {
        if ($client->byHand) {
            return Verdict::staff('This client\'s parcels are entered by hand.');
        }
        if ($client->vendorId === null) {
            return Verdict::staff('Choose which DMS client this WhatsApp group is.');
        }
        if ($label->unclear) {
            return Verdict::staff('The label isn\'t clear.'.($label->note !== '' ? ' '.$label->note : ''));
        }
        if (! $label->readAlike) {
            return Verdict::staff('The phone or amount was read two ways.');
        }
        if ($label->exchange) {
            return Verdict::staff('An exchange or return.');
        }
        if (($other = $this->otherCourier($label)) !== null) {
            return Verdict::staff("The label names another way of sending: {$other}.");
        }

        $phone = $label->phones[0] ?? '';
        foreach ($label->phones as $number) {
            if (! preg_match('/^9[678]\d{8}$/', $number)) {
                return Verdict::staff("The phone {$number} isn't a 10-digit mobile number.");
            }
        }
        if ($phone === '') {
            return Verdict::staff('No phone on the label.');
        }
        if (count($label->phones) > 2) {
            return Verdict::staff('More than two phones on the label.');
        }

        $amount = $this->amount($label, $client);
        if (is_string($amount)) {
            return Verdict::staff($amount);
        }

        if ($label->address === '') {
            return Verdict::staff('No address on the label.');
        }
        $place = $this->places->decide($label->address);
        if ($place->side === PlaceAnswer::UNSURE) {
            return Verdict::staff($place->why);
        }

        if ($place->side === PlaceAnswer::INSIDE) {
            return $client->insideByPackrs
                ? Verdict::enter($place, null, $amount)
                : Verdict::staff('This client sends valley parcels another way.');
        }

        if (! $client->outsideByNcm) {
            return Verdict::staff('This client sends parcels outside the valley another way.');
        }
        $delivery = $label->delivery !== 'none' ? $label->delivery : $client->outsideDelivery;

        return $delivery !== null
            ? Verdict::enter($place, $delivery, $amount)
            : Verdict::staff('The label doesn\'t say home or branch delivery.');
    }

    /** The amount to collect, or why it can't be told. */
    private function amount(Reading $label, ClientRule $client): int|string
    {
        if ($label->paid) {
            // "Paid 2,119" is what the thing cost. "Paid + charge" still owes something.
            return $label->plusCharge ? 'Paid, but the label asks for a charge as well.' : 0;
        }
        if ($label->amount === null) {
            return 'No amount on the label, and it doesn\'t say paid.';
        }
        $amount = $label->amount;
        if ($label->plusCharge) {
            if ($client->charge === null) {
                return 'The label says "+ charge", and this client\'s charge isn\'t set.';
            }
            $amount += $client->charge;
        }

        return $amount > self::LARGE ? 'The amount is over Rs '.number_format(self::LARGE).'.' : $amount;
    }

    private function otherCourier(Reading $label): ?string
    {
        if ($label->otherCourier !== '') {
            return $label->otherCourier;
        }
        $said = ' '.preg_replace('/[^a-z]+/', ' ', mb_strtolower($label->note.' '.$label->address)).' ';
        foreach ($this->otherCouriers as $word) {
            if (str_contains($said, " {$word} ")) {
                return $word;
            }
        }

        return null;
    }
}
