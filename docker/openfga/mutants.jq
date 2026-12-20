# Reads an authorization model in JSON and writes one mutant per line: {"name", "group", "model"}.
# A mutant drops one operand of a union or an intersection, the subtracted part of an exclusion or one of several
# allowed types; a relation that is only its one allowed type allows another type instead, one mutant per type, of
# which test.sh tries the first valid one of the group.

def types_text:
  map(.type
      + (if .relation then "#" + .relation elif .wildcard then ":*" else "" end)
      + (if (.condition // "") != "" then " with " + .condition else "" end))
  | "[" + join(", ") + "]";

def text($types):
  if has("this") then $types | types_text
  elif has("computedUserset") then .computedUserset.relation
  elif has("tupleToUserset") then .tupleToUserset.computedUserset.relation + " from " + .tupleToUserset.tupleset.relation
  elif has("union") then "(" + (.union.child | map(text($types)) | join(" or ")) + ")"
  elif has("intersection") then "(" + (.intersection.child | map(text($types)) | join(" and ")) + ")"
  elif has("difference") then "(" + (.difference.base | text($types)) + " but not " + (.difference.subtract | text($types)) + ")"
  else tojson
  end;

def uses_this: any(.. | objects; has("this"));

. as $model
| [$model.type_definitions[].type] as $all_types
| range(0; $model.type_definitions | length) as $i
| $model.type_definitions[$i] as $definition
| ($definition.relations // {} | keys[]) as $relation
| $definition.relations[$relation] as $rewrite
| ($definition.metadata.relations[$relation].directly_related_user_types // []) as $types
| ["type_definitions", $i, "relations", $relation] as $at
| ["type_definitions", $i, "metadata", "relations", $relation, "directly_related_user_types"] as $types_at
| "\($definition.type)#\($relation)" as $label
| def mutant($name; $group; $rewritten):
    {
      name: $name,
      group: $group,
      model: ($model | setpath($at; $rewritten) | if $rewritten | uses_this then . else setpath($types_at; []) end)
    };
  (
    $rewrite
    | path(.. | objects | select(has("union") or has("intersection"))) as $p
    | ($rewrite | getpath($p)) as $node
    | (if $node | has("union") then "union" else "intersection" end) as $operator
    | $node[$operator].child as $children
    | range(0; $children | length) as $k
    | (if ($children | length) == 2
       then $children[1 - $k]
       else {($operator): {child: ($children | del(.[$k]))}}
       end) as $rest
    | "\($label) without \($children[$k] | text($types))" as $name
    | mutant($name; $name; $rewrite | setpath($p; $rest))
  ),
  (
    $rewrite
    | path(.. | objects | select(has("difference"))) as $p
    | ($rewrite | getpath($p)) as $node
    | "\($label) without but not \($node.difference.subtract | text($types))" as $name
    | mutant($name; $name; $rewrite | setpath($p; $node.difference.base))
  ),
  (
    select($types | length > 1)
    | range(0; $types | length) as $k
    | "\($label) without \([$types[$k]] | types_text) of \($types | types_text)" as $name
    | {name: $name, group: $name, model: ($model | setpath($types_at; $types | del(.[$k])))}
  ),
  (
    select($rewrite == {this: {}} and ($types | length) == 1)
    | $all_types[]
    | select(. != $types[0].type) as $other
    | "\($label) allows [\($other)] instead of \($types | types_text)" as $name
    | {name: $name, group: "\($label) allows another type", model: ($model | setpath($types_at; [{type: $other}]))}
  )
