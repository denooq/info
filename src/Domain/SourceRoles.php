<?php
declare(strict_types=1);
namespace Customs\Domain;

final class SourceRoles
{
    public static function data(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__,2).'/resources/registry/source-roles.v2.json'),true,512,JSON_THROW_ON_ERROR);
    }
    public static function forCode(?string $code): ?string
    {
        foreach(self::data()['roles'] as $role=>$item) if(in_array($code,$item['codes'],true)) return $role;
        return null;
    }
    /** Rank of a document code in the graph priority (graph-priorities.v4.json). */
    public static function rank(string $graphId, ?string $code): ?int
    {
        return GraphPriorities::rank($graphId, $code);
    }
}
