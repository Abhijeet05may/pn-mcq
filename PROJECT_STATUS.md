# Project Status and Conversion Notes

## Required Word Document Conversion Checklist

Before importing any `.docx` file into the question bank, the following manual conversions **must** be performed:

- [ ] **Convert to Office Math**: All equations must be converted from the old Equation Editor (`Equation.3` OLE objects) to modern Office Math. *This is not optional; real chapter files have been found to contain dozens of `Equation.3` objects which will fail to import otherwise.*
- [ ] **Grouped shapes to pictures**: A figure drawn inside Word — lines,
      arrows and text boxes grouped together — has no image file at all,
      so no converter can extract it. Turn it into a real picture:
      right-click → **Save as Picture** → PNG, then insert the PNG in its
      place. Paste Special as **Bitmap** or **PNG** also works; **never**
      Enhanced Metafile or Windows Metafile — those are EMF and WMF, the
      formats no browser can draw, which is the problem being solved.

      Alternatively, leave them and replace the figure from the import
      preview screen after uploading.

### Verification Step
Before uploading the document:
1. Unzip the `.docx` file.
2. Open `word/document.xml`.
3. Search for `Equation.3`.
**There should be none.** If any are found, the document has not been fully converted and the import will fail to parse those equations correctly.
