// Cliente MPPS de ensayo (N-CREATE / N-SET) sobre DCMTK, para probar rad:mpps-scp sin una modalidad.
// DCMTK no trae una herramienta MPPS SCU; esta usa su clase DcmSCU tal cual (la misma pila que usan
// findscu y storescu). Compilar: ver tools/dicom/README.md.
//
// Uso:
//   mppsscu <host> <puerto> <AE llamado> <AE propio> create <SOP Instance UID> <dataset.dcm> [implicit]
//   mppsscu <host> <puerto> <AE llamado> <AE propio> set    <SOP Instance UID> <dataset.dcm> [implicit]
// Sale con 0 si la respuesta DIMSE es 0x0000 e imprime el estado recibido.
#include "dcmtk/config/osconfig.h"
#include "dcmtk/dcmnet/scu.h"
#include "dcmtk/dcmdata/dcfilefo.h"
#include "dcmtk/dcmdata/dcuid.h"
#include <cstdio>
#include <cstdlib>
#include <cstring>

int main(int argc, char *argv[])
{
    if (argc < 8) {
        std::fprintf(stderr, "uso: mppsscu host puerto aec aet create|set sopInstanceUID dataset.dcm [implicit]\n");
        return 2;
    }
    const OFString op = argv[5];
    const bool implicitOnly = argc > 8 && std::strcmp(argv[8], "implicit") == 0;

    DcmFileFormat file;
    if (file.loadFile(argv[7]).bad()) {
        std::fprintf(stderr, "no se pudo leer %s\n", argv[7]);
        return 2;
    }

    DcmSCU scu;
    scu.setPeerHostName(argv[1]);
    scu.setPeerPort(static_cast<Uint16>(std::atoi(argv[2])));
    scu.setPeerAETitle(argv[3]);
    scu.setAETitle(argv[4]);
    OFList<OFString> ts;
    if (!implicitOnly) ts.push_back(UID_LittleEndianExplicitTransferSyntax);
    ts.push_back(UID_LittleEndianImplicitTransferSyntax);
    scu.addPresentationContext(UID_ModalityPerformedProcedureStepSOPClass, ts);

    if (scu.initNetwork().bad() || scu.negotiateAssociation().bad()) {
        std::fprintf(stderr, "no se pudo asociar\n");
        return 3;
    }
    const T_ASC_PresentationContextID pc = scu.findPresentationContextID(UID_ModalityPerformedProcedureStepSOPClass, "");
    if (pc == 0) {
        std::fprintf(stderr, "MPPS no aceptado por el SCP\n");
        return 3;
    }

    Uint16 status = 0xFFFF;
    DcmDataset *rsp = NULL;
    OFCondition cond = op == "create"
        ? scu.sendNCREATERequest(pc, argv[6], file.getDataset(), rsp, status)
        : scu.sendNSETRequest(pc, argv[6], file.getDataset(), rsp, status);
    delete rsp;
    scu.releaseAssociation();

    if (cond.bad()) {
        std::fprintf(stderr, "error DIMSE: %s\n", cond.text());
        return 4;
    }
    std::printf("%s estado=0x%04X\n", op.c_str(), status);
    return status == 0 ? 0 : 1;
}
