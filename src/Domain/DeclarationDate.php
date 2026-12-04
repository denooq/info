<?php
declare(strict_types=1);
namespace Customs\Domain;

final class DeclarationDate
{
    public static function today(int $timestamp): string
    {
        return (new \DateTimeImmutable('@'.$timestamp))->setTimezone(new \DateTimeZone('Asia/Qyzylorda'))->format('Y-m-d');
    }

    public static function defaults(array $draft, int $timestamp): array
    {
        if (($draft['declaration']['signatureDate'] ?? null) === null) {
            $draft['declaration']['signatureDate']=self::today($timestamp);
            $draft['fieldStates']['declaration/_/signatureDate']=self::meta('current_date');
        }
        $date=$draft['declaration']['signatureDate'];
        if (($draft['declaration']['calculationDate'] ?? null)!==$date) {
            $draft['declaration']['calculationDate']=$date;
            $draft['fieldStates']['declaration/_/calculationDate']=self::meta('linked');
        }
        return $draft;
    }

    public static function meta(string $status): array
    {
        return ['status'=>$status,'candidateId'=>null,'evidenceIds'=>[],'conflict'=>false,'needsReview'=>false];
    }
}
