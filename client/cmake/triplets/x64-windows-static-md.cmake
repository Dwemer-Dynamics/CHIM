set(VCPKG_TARGET_ARCHITECTURE x64)
set(VCPKG_CRT_LINKAGE dynamic)
set(VCPKG_LIBRARY_LINKAGE static)

# DirectXTex links OpenMP for BC6H/BC7 compression, which chim never uses, and that would make
# chim.dll depend on vcomp140.dll.
if(PORT STREQUAL "directxtex")
    set(VCPKG_CMAKE_CONFIGURE_OPTIONS -DBC_USE_OPENMP=OFF)
endif()
