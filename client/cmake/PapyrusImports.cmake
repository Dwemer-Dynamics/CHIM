# Stops the papyrus target before the compiler runs when the first SKI_ConfigBase.psc in the
# import folders (CHIM_PAPYRUS_IMPORTS, in compiler search order) is not the full source that
# declares OnConfigManagerReady, which CHIM_MCMConfig overrides. Run with cmake -P.

if(NOT DEFINED CHIM_PAPYRUS_IMPORTS)
	message(FATAL_ERROR "PapyrusImports.cmake needs -DCHIM_PAPYRUS_IMPORTS=<folders>.")
endif()

set(requiredScript "SKI_ConfigBase.psc")
# Papyrus is not case sensitive, so the source is lowered before the declaration is matched. The
# leading newline lets a declaration on the first line match; a commented-out one does not.
set(fullSourceDeclaration "\n[ \t]*event[ \t]+onconfigmanagerready[ \t]*\\(")

# Describes every import folder in search order and remembers the first copy and the first full one.
set(firstCopy "")
set(firstFullFolder "")
set(searchReport "")
foreach(importFolder IN LISTS CHIM_PAPYRUS_IMPORTS)
	set(candidate "${importFolder}/${requiredScript}")
	if(NOT IS_DIRECTORY "${importFolder}")
		string(APPEND searchReport "\n  ${importFolder}: folder not found")
	elseif(NOT EXISTS "${candidate}")
		string(APPEND searchReport "\n  ${importFolder}: no ${requiredScript}")
	else()
		file(READ "${candidate}" candidateSource)
		string(TOLOWER "\n${candidateSource}" candidateSource)
		string(REGEX MATCH "${fullSourceDeclaration}" fullSourceMatch "${candidateSource}")
		if(fullSourceMatch)
			string(APPEND searchReport "\n  ${importFolder}: full ${requiredScript}")
			if(NOT firstFullFolder)
				set(firstFullFolder "${importFolder}")
			endif()
		else()
			string(APPEND searchReport "\n  ${importFolder}: SDK ${requiredScript}, without OnConfigManagerReady")
		endif()
		if(NOT firstCopy)
			set(firstCopy "${candidate}")
			set(firstCopyIsFull "${fullSourceMatch}")
		endif()
	endif()
endforeach()

if(firstCopy AND firstCopyIsFull)
	return()
endif()

# The user's own folders, without papyrus/Source, which the build always puts first.
set(userFolders "${CHIM_PAPYRUS_IMPORTS}")
list(REMOVE_AT userFolders 0)
if(firstFullFolder)
	list(REMOVE_ITEM userFolders "${firstFullFolder}")
	set(suggestedFolders "${firstFullFolder};${userFolders}")
	set(problem "the compiler would use the SDK copy ${firstCopy}, which leaves out OnConfigManagerReady and hides the full copy in ${firstFullFolder}")
	set(remedy "Put the folder with the full source first and reconfigure:")
else()
	set(suggestedFolders "<folder with the full MCM script sources>;${userFolders}")
	if(firstCopy)
		set(problem "the first copy found, ${firstCopy}, is the SDK copy, which leaves out OnConfigManagerReady")
	else()
		set(problem "no import folder has ${requiredScript}")
	endif()
	set(remedy "Get the full MCM script sources (the source folder named in docs/build-and-deploy.md), then reconfigure with that folder first:")
endif()
message(FATAL_ERROR
	"CHIM_MCMConfig needs the full ${requiredScript}, but ${problem}. The Papyrus compiler was not run.\n"
	"Import folders, in the order the compiler searches them:${searchReport}\n"
	"${remedy}\n"
	"  cmake -S <CHIM source> -B <build folder> \"-DCHIM_PAPYRUS_IMPORT_DIRS=${suggestedFolders}\"\n"
	"  cmake --build <build folder> --config Release --target papyrus")
