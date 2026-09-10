# Project Status and Conversion Notes

## Required Word Document Conversion Checklist

Before importing any `.docx` file into the question bank, the following manual conversions **must** be performed:

- [ ] **Convert to Office Math**: All equations must be converted from the old Equation Editor (`Equation.3` OLE objects) to modern Office Math. *This is not optional; real chapter files have been found to contain dozens of `Equation.3` objects which will fail to import otherwise.*
- [ ] **Grouped Shapes to Pictures**: Any figure drawn directly inside Word (e.g., text boxes over lines) must be grouped into a single object, copied, and pasted back as a **Picture (Enhanced Metafile)**. If a figure imports as a blank box, it is because it was left as a Word drawing object instead of being converted to a picture.

### Verification Step
Before uploading the document:
1. Unzip the `.docx` file.
2. Open `word/document.xml`.
3. Search for `Equation.3`.
**There should be none.** If any are found, the document has not been fully converted and the import will fail to parse those equations correctly.
