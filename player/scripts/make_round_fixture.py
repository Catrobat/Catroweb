"""Builds player/fixtures/round-not-a-number.catrobat from Catroid's catrobatTests/formula/testRoundFunction.catrobat.
Usage: python3 make_round_fixture.py <testRoundFunction.catrobat> <out.catrobat>"""
import sys, zipfile
src, out = sys.argv[1], sys.argv[2]
x = zipfile.ZipFile(src).read("code.xml").decode()
x = x.replace("<programName>testRoundFunction</programName>", "<programName>round-not-a-number</programName>")


def leaf(kind, value, left="", right=""):
    child = lambda tag, inner: f"<{tag}>{inner}</{tag}>" if inner else ""
    return f"<additionalChildren/>{child('leftChild', left)}{child('rightChild', right)}<type>{kind}</type><value>{value}</value>"


# 0 / 0 is NaN in Catroid.
rounded = leaf("FUNCTION", "ROUND", leaf("OPERATOR", "DIVIDE", leaf("NUMBER", "0"), leaf("NUMBER", "0")))
brick = f"""<brick type="AssertEqualsBrick">
                  <commentedOut>false</commentedOut>
                  <formulaList>
                    <formula category="ASSERT_EQUALS_ACTUAL">{rounded}</formula>
                    <formula category="ASSERT_EQUALS_EXPECTED">{leaf("NUMBER", "0")}</formula>
                  </formulaList>
                </brick>
                """
finish = x.index('<brick type="FinishStageBrick">')
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("code.xml", x[:finish] + brick + x[finish:])
