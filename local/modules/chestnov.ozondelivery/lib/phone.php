<?php
namespace Chestnov\OzonDelivery;

final class Phone
{
    /** Seller accepts 7XXXXXXXXXX. The business endpoint additionally expects "+". */
    public static function normalize(string $phone): string
    {
        if (!preg_match('/^\+?[\d ()-]+$/D', trim($phone))) {
            throw new \DomainException('Проверьте номер телефона получателя.');
        }
        $digits = preg_replace('/\D/', '', $phone);
        if (!preg_match('/^(?:7|8)?(\d{10})$/D', $digits, $matches)) {
            throw new \DomainException('Укажите российский номер телефона из 10 или 11 цифр.');
        }
        return '7' . $matches[1];
    }
}
