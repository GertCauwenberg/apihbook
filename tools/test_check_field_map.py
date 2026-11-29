"""Tests for tools/check_field_map.py.

Run with:  python3 -m unittest discover -s tools -v
       or: python3 tools/test_check_field_map.py
"""

from __future__ import annotations

import json
import shutil
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import check_field_map as cfm  # noqa: E402  (path shim above)

FIXTURE_FUNCTION = """
class Example {
    public function hb_create_resa() {
        $check_in = $_POST['hb-details-check-in'];
        if ( isset( $_POST['hb_option'] ) ) {
            $x = $_POST['hb_option'];
        }
        $name = 'hb-select-accom-num-accom-' . $accom_id . '-multi-accom-' . ( $n + 1 );
        $unit = intval( $_POST[ $name ] );
        if ( $_POST['hb-details-is-admin'] == 'yes' ) {
            $status = $_POST['hb-new-resa-status'];
        }
    }

    public function other() {
        $ignored = $_POST['not-scanned'];
    }
}
"""


class ExtractFunctionTest(unittest.TestCase):
    def test_extracts_only_the_named_function(self) -> None:
        body = cfm.extract_function(FIXTURE_FUNCTION, "hb_create_resa")
        self.assertIn("hb-details-check-in", body)
        self.assertNotIn("not-scanned", body)

    def test_missing_function_raises(self) -> None:
        with self.assertRaises(ValueError):
            cfm.extract_function(FIXTURE_FUNCTION, "nope")

    def test_braces_in_strings_are_ignored(self) -> None:
        source = "function f() { $a = '}'; return 1; } function g() { return 2; }"
        body = cfm.extract_function(source, "f")
        self.assertIn("return 1", body)
        self.assertNotIn("return 2", body)

    def test_braces_in_default_parameters_are_ignored(self) -> None:
        source = "function f($fmt = '{y}') { return 1; } function g() { return 2; }"
        body = cfm.extract_function(source, "f")
        self.assertIn("return 1", body)
        self.assertNotIn("return 2", body)

    def test_class_scoping_finds_function_in_class(self) -> None:
        source = (
            "class Outer { function f() { return 'outer'; } }\n"
            "class Target { function f() { return 'target'; } }"
        )
        body = cfm.extract_function(source, "f", class_name="Target")
        self.assertIn("'target'", body)

    def test_class_scoping_rejects_function_outside_class(self) -> None:
        source = "class Target { } function f() { return 1; }"
        with self.assertRaises(ValueError):
            cfm.extract_function(source, "f", class_name="Target")

    def test_comment_mentioning_function_is_not_matched(self) -> None:
        source = "// function f() { oops }\nfunction f() { return 1; }"
        body = cfm.extract_function(source, "f")
        self.assertIn("return 1", body)


class FindPostExpressionsTest(unittest.TestCase):
    def setUp(self) -> None:
        self.body = cfm.extract_function(FIXTURE_FUNCTION, "hb_create_resa")

    def test_finds_literal_and_variable_subscripts(self) -> None:
        expressions = cfm.find_post_expressions(self.body)
        self.assertIn("'hb-details-check-in'", expressions)
        self.assertIn("$name", expressions)
        self.assertIn("'hb-details-is-admin'", expressions)

    def test_nested_brackets_in_subscript(self) -> None:
        body = "function f() { $v = $_POST[ 'hb_' . $field['id'] ]; }"
        expressions = cfm.find_post_expressions(cfm.extract_function(body, "f"))
        self.assertEqual(expressions, ["'hb_' . $field['id']"])

    def test_post_in_comment_is_ignored(self) -> None:
        body = "function f() { // $_POST['from-comment']\n $v = $_POST['real']; }"
        expressions = cfm.find_post_expressions(cfm.extract_function(body, "f"))
        self.assertEqual(expressions, ["'real'"])

    def test_post_in_string_is_ignored(self) -> None:
        body = "function f() { $doc = 'uses $_POST[in-string] here'; }"
        self.assertEqual(cfm.find_post_expressions(body), [])

    def test_post_in_heredoc_is_ignored(self) -> None:
        body = (
            "function f() {\n"
            "$doc = <<<EOT\n$_POST['in-heredoc'] and a } brace\nEOT;\n"
            "$v = $_POST['real'];\n}"
        )
        expressions = cfm.find_post_expressions(cfm.extract_function(body, "f"))
        self.assertEqual(expressions, ["'real'"])

    def test_unbalanced_subscript_raises(self) -> None:
        with self.assertRaises(ValueError):
            cfm.find_post_expressions("function f() { $v = $_POST[ 'x'; }")


class SignatureTest(unittest.TestCase):
    def test_literal_expression(self) -> None:
        signatures = cfm.expression_signatures("'hb-details-check-in'", "")
        self.assertEqual(signatures, {("hb-details-check-in",)})

    def test_double_quoted_literal_expression(self) -> None:
        signatures = cfm.expression_signatures('"hb-new-field"', "")
        self.assertEqual(signatures, {("hb-new-field",)})

    def test_concatenated_expression_has_wildcards_dropped(self) -> None:
        signatures = cfm.expression_signatures("'hb_' . $field['id']", "")
        self.assertEqual(signatures, {("hb_",)})

    def test_array_key_literals_are_not_signatures(self) -> None:
        signatures = cfm.expression_signatures("'hb_' . $field['id']", "")
        self.assertNotIn("id", signatures)

    def test_empty_literal_fragments_are_dropped(self) -> None:
        signatures = cfm.expression_signatures("'a' . '' . 'b'", "")
        self.assertEqual(signatures, {("a", "b")})

    def test_bare_variable_resolves_via_assignment(self) -> None:
        body = (
            "function f() {"
            " $name = 'hb-select-accom-num-accom-' . $id . '-multi-accom-' . $n;"
            " $v = $_POST[ $name ];"
            " }"
        )
        body = cfm.extract_function(body, "f")
        signatures = cfm.expression_signatures("$name", body)
        self.assertEqual(
            signatures,
            {("hb-select-accom-num-accom-", "-multi-accom-")},
        )

    def test_bare_variable_with_two_assignments(self) -> None:
        body = (
            "function f() {"
            " $id = 'a';"
            " if ( $c ) { $name = 'hb-option-' . $x . '-multi-accom-global'; }"
            " else { $name = 'hb-option-' . $x . '-multi-accom-' . $n; }"
            " $v = $_POST[ $name ];"
            " }"
        )
        body = cfm.extract_function(body, "f")
        signatures = cfm.expression_signatures("$name", body)
        self.assertEqual(
            signatures,
            {("hb-option-", "-multi-accom-global"), ("hb-option-", "-multi-accom-")},
        )

    def test_assignment_with_semicolon_in_string(self) -> None:
        body = (
            "function f() {"
            " $name = 'hb-a;b' . $id;"
            " $v = $_POST[ $name ];"
            " }"
        )
        body = cfm.extract_function(body, "f")
        signatures = cfm.expression_signatures("$name", body)
        self.assertEqual(signatures, {("hb-a;b",)})

    def test_array_key_arrow_is_not_assignment(self) -> None:
        body = (
            "function f() {"
            " $map = array( $name => 'hb-fake' );"
            " $v = $_POST[ $name ];"
            " }"
        )
        body = cfm.extract_function(body, "f")
        with self.assertRaises(ValueError):
            cfm.expression_signatures("$name", body)

    def test_chained_assignment_is_detected(self) -> None:
        body = (
            "function f() {"
            " $other = $name = 'hb-chained';"
            " $v = $_POST[ $name ];"
            " }"
        )
        body = cfm.extract_function(body, "f")
        signatures = cfm.expression_signatures("$name", body)
        self.assertEqual(signatures, {("hb-chained",)})

    def test_unresolvable_variable_raises(self) -> None:
        body = "function f() { if ( $name == 'x' ) {} $v = $_POST[ $name ]; }"
        body = cfm.extract_function(body, "f")
        with self.assertRaises(ValueError):
            cfm.expression_signatures("$name", body)

    def test_unparseable_expression_raises(self) -> None:
        with self.assertRaises(ValueError):
            cfm.expression_signatures("$obj->key", "")

    def test_map_signature_placeholder_split(self) -> None:
        self.assertEqual(
            cfm.map_signature("hb-option-{id}-multi-accom-{n}", "dynamic"),
            ("hb-option-", "-multi-accom-"),
        )
        self.assertEqual(cfm.map_signature("hb_email", "literal"), ("hb_email",))

    def test_map_signature_invalid_kind_raises(self) -> None:
        with self.assertRaises(ValueError):
            cfm.map_signature("hb_email", "litreal")


class EndToEndCheckTest(unittest.TestCase):
    """Run check() against a synthetic plugin tree in a temp directory."""

    def _build_source(self, create_resa_body: str) -> Path:
        root = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, root, ignore_errors=True)
        hbook = root / "hbook"
        (hbook / "front-end").mkdir(parents=True)
        (hbook / "utils").mkdir()
        (hbook / "hbook.php").write_text(
            "<?php\n/**\n * Plugin Name: HBook\n * Version: 2.2.1\n */\n"
        )
        (hbook / "front-end" / "front-end-ajax-actions.php").write_text(
            "<?php\nclass HbFrontEndAjaxActions {\n" + create_resa_body + "\n}\n"
        )
        (hbook / "utils" / "utils.php").write_text(
            "<?php\nclass HbUtils {\n"
            "    public function get_posted_customer_info() {\n"
            "        $email = $_POST['hb_email'];\n"
            "    }\n"
            "    public function get_posted_additional_booking_info() {\n"
            "        $v = $_POST[ 'hb_' . $field['id'] ];\n"
            "    }\n"
            "}\n"
        )
        return root

    def _write_map(self, root: Path, fields: list[dict[str, object]]) -> Path:
        spec = {
            "meta": {"hbook_version": "2.2.1"},
            "functions": {
                "hb_create_resa": {
                    "file": "hbook/front-end/front-end-ajax-actions.php",
                    "class": "HbFrontEndAjaxActions",
                    "fields": fields,
                },
                "get_posted_customer_info": {
                    "file": "hbook/utils/utils.php",
                    "class": "HbUtils",
                    "fields": [
                        {"key": "hb_email", "kind": "literal", "isset_guarded": True}
                    ],
                },
                "get_posted_additional_booking_info": {
                    "file": "hbook/utils/utils.php",
                    "class": "HbUtils",
                    "fields": [
                        {
                            "key": "hb_{field_id}",
                            "kind": "dynamic",
                            "isset_guarded": True,
                        }
                    ],
                },
            },
        }
        map_path = root / "map.json"
        map_path.write_text(json.dumps(spec))
        return map_path

    def test_clean_map_passes(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "    }"
        )
        map_path = self._write_map(
            root,
            [{"key": "hb-details-check-in", "kind": "literal", "isset_guarded": True}],
        )
        self.assertEqual(cfm.check(root, map_path), [])

    def test_unmapped_access_fails(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "        $b = $_POST['hb-unmapped'];\n"
            "    }"
        )
        map_path = self._write_map(
            root,
            [{"key": "hb-details-check-in", "kind": "literal", "isset_guarded": True}],
        )
        problems = cfm.check(root, map_path)
        self.assertTrue(any("hb-unmapped" in p for p in problems))

    def test_unmapped_double_quoted_access_fails(self) -> None:
        root = self._build_source(
            '    public function hb_create_resa() {\n'
            '        $b = $_POST["hb-double-quoted"];\n'
            "    }"
        )
        map_path = self._write_map(root, [])
        problems = cfm.check(root, map_path)
        self.assertTrue(any("hb-double-quoted" in p for p in problems))

    def test_stale_entry_fails(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "    }"
        )
        map_path = self._write_map(
            root,
            [
                {
                    "key": "hb-details-check-in",
                    "kind": "literal",
                    "isset_guarded": True,
                },
                {"key": "hb-removed", "kind": "literal", "isset_guarded": True},
            ],
        )
        problems = cfm.check(root, map_path)
        self.assertTrue(any("stale" in p and "hb-removed" in p for p in problems))

    def test_dynamic_map_entry_covers_variable_access(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $name = 'hb-option-' . $id . '-multi-accom-' . $n;\n"
            "        $v = $_POST[ $name ];\n"
            "    }"
        )
        map_path = self._write_map(
            root,
            [
                {
                    "key": "hb-option-{id}-multi-accom-{n}",
                    "kind": "dynamic",
                    "isset_guarded": True,
                }
            ],
        )
        self.assertEqual(cfm.check(root, map_path), [])

    def test_unresolvable_subscript_is_reported_not_silently_passed(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $v = $_POST[ $never_assigned ];\n"
            "    }"
        )
        map_path = self._write_map(root, [])
        problems = cfm.check(root, map_path)
        self.assertTrue(any("cannot resolve" in p for p in problems))

    def test_version_mismatch_fails(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "    }"
        )
        map_path = self._write_map(
            root,
            [{"key": "hb-details-check-in", "kind": "literal", "isset_guarded": True}],
        )
        spec = json.loads(map_path.read_text())
        spec["meta"]["hbook_version"] = "9.9.9"
        map_path.write_text(json.dumps(spec))
        problems = cfm.check(root, map_path)
        self.assertTrue(any("version" in p for p in problems))

    def test_version_prefix_is_not_accepted(self) -> None:
        # 2.2.1 must not match a 2.2.10 plugin header.
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "    }"
        )
        (root / "hbook" / "hbook.php").write_text(
            "<?php\n/**\n * Plugin Name: HBook\n * Version: 2.2.10\n */\n"
        )
        map_path = self._write_map(
            root,
            [{"key": "hb-details-check-in", "kind": "literal", "isset_guarded": True}],
        )
        problems = cfm.check(root, map_path)
        self.assertTrue(any("version" in p for p in problems))

    def test_malformed_map_raises_value_error(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "    }"
        )
        map_path = self._write_map(root, [])
        spec = json.loads(map_path.read_text())
        del spec["functions"]["hb_create_resa"]["file"]
        map_path.write_text(json.dumps(spec))
        with self.assertRaises(ValueError):
            cfm.check(root, map_path)

    def test_invalid_kind_raises_value_error(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "    }"
        )
        map_path = self._write_map(
            root,
            [{"key": "hb-details-check-in", "kind": "litreal"}],
        )
        with self.assertRaises(ValueError):
            cfm.check(root, map_path)

    def test_source_as_zip(self) -> None:
        root = self._build_source(
            "    public function hb_create_resa() {\n"
            "        $a = $_POST['hb-details-check-in'];\n"
            "    }"
        )
        map_path = self._write_map(
            root,
            [{"key": "hb-details-check-in", "kind": "literal", "isset_guarded": True}],
        )
        zip_path = root / "hbook.zip"
        with zipfile.ZipFile(zip_path, "w") as zf:
            for path in (root / "hbook").rglob("*"):
                if path.is_file():
                    zf.write(path, path.relative_to(root).as_posix())
        self.assertEqual(cfm.check(zip_path, map_path), [])


if __name__ == "__main__":
    unittest.main()
