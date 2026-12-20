# Reads a model test file in JSON and writes it for a mutant: on the model ./mutant.json, with the tuple files of
# $files inlined and without the tuples that the mutant in $model does not allow.

$model[0] as $mutant
| $files[0] as $tuple_files
| def allowed:
    (.object | split(":")[0]) as $object_type
    | .relation as $relation
    | (.user | split(":")[0]) as $user_type
    | (.user | sub("^[^:]*:"; "")) as $user_id
    | (if $user_id | test("#") then $user_id | split("#")[-1] else null end) as $user_relation
    | (.condition.name // "") as $condition
    | any(
        $mutant.type_definitions[]
        | select(.type == $object_type)
        | (.metadata.relations[$relation].directly_related_user_types // [])[];
        .type == $user_type
        and (.relation // null) == $user_relation
        and has("wildcard") == ($user_id == "*")
        and (.condition // "") == $condition
    );
  def inlined:
    .tuples = ((.tuples // []) + ([.tuple_file // empty, (.tuple_files // [])[]] | map($tuple_files[.]) | add // [])
        | map(select(allowed)))
    | del(.tuple_file, .tuple_files);
  .model_file = "./mutant.json"
  | del(.model)
  | inlined
  | .tests |= map(inlined)
